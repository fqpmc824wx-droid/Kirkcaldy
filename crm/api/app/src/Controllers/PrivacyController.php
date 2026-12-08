<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Http\Response;
use KD\Domain\Erase;
use KD\Domain\Leads;
use KD\Domain\Text;

/**
 * Erase a person and give one person their data (security hardening B7, V21/V32; DESIGN §10.5; CONTRACT §9.30–9.32,
 * M37). Owner only (`erase`, `export`), after a re-auth; never on a one-tap-link device (those permissions are never
 * on a link session).
 */
final class PrivacyController
{
    /**
     * POST /api/leads/{id}/erase {confirm, why?} (re-auth). `confirm` is the person's name as shown, typed (case and
     * spaces don't matter): the whole sign-up goes. Typed as one family member's first (or full) name instead, only
     * that member goes (the person page's one box does both). `why` is one of Erase::WHY; left out, it is 'retention'
     * while the 6-month "erase or keep?" flag is open, else 'asked'. The name typed is never stored.
     */
    public static function erase(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $given = array_key_exists('why', $b) ? self::why($b) : null;
        return Db::tx(static function () use ($req, $b, $given, $ctx): array {
            $lead = Leads::find($req->param('id'), true);
            if ((int)$lead['is_practice'] === 1) {
                throw HttpError::rule('not_allowed_now', 'The Practice Patient can\'t be erased. Use Reset the Practice Patient instead.');
            }
            $why = $given ?? (Db::val("SELECT 1 FROM flag WHERE lead_id = :l AND kind = 'retention_review' AND resolved_at IS NULL LIMIT 1", ['l' => (int)$lead['id']]) !== null ? 'retention' : 'asked');
            $typed = is_string($b['confirm'] ?? null) ? Text::nameNorm($b['confirm']) : '';
            if ($typed !== '' && $typed !== Text::nameNorm((string)$lead['name'])) {
                $members = array_values(array_filter(
                    \KD\Domain\Names::persons(Db::all("SELECT * FROM person WHERE lead_id = :l AND role = 'member' AND erased_at IS NULL FOR UPDATE", ['l' => (int)$lead['id']])),
                    static fn($p) => in_array($typed, [Text::nameNorm((string)$p['first_name']), Text::nameNorm(trim($p['first_name'] . ' ' . $p['last_name']))], true)
                ));
                if (count($members) > 1) {
                    throw HttpError::validation(['confirm' => 'Two people on this sign-up have that first name: type their full name.']);
                }
                if (count($members) === 1) {
                    $p = $members[0];
                    Erase::member($p, $why);
                    return ['erased' => true, 'id' => $p['public_id'], 'member' => true, 'persons' => 1,
                        'still_to_do' => ['Only ' . $p['first_name'] . ' was erased; the rest of the sign-up stays.']];
                }
            }
            self::confirm($b, (string)$lead['name']);
            $todo = self::stillToDo($lead);
            $r = Erase::lead($lead, $why);
            return ['erased' => true, 'id' => $lead['public_id'], 'persons' => $r['persons'], 'still_to_do' => $todo];
        });
    }

    /** POST /api/persons/{id}/erase {confirm, why} (re-auth): one family member; `confirm` is their first name. */
    public static function erasePerson(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $why = self::why($b);
        return Db::tx(static function () use ($req, $b, $why, $ctx): array {
            $p = \KD\Domain\Names::personOrNull(Db::one('SELECT * FROM person WHERE public_id = :p AND erased_at IS NULL FOR UPDATE', ['p' => $req->param('id')]));
            if ($p === null) {
                throw HttpError::notFound('No such person.');
            }
            $lead = Leads::find((string)Db::val('SELECT public_id FROM `lead` WHERE id = :id', ['id' => (int)$p['lead_id']]), true);
            if ($p['role'] === 'main') {
                throw HttpError::rule('not_allowed_now', 'This is the person who signed up. Erase the whole sign-up instead.');
            }
            if ((int)$lead['is_practice'] === 1) {
                throw HttpError::rule('not_allowed_now', 'The Practice Patient can\'t be erased. Use Reset the Practice Patient instead.');
            }
            self::confirm($b, trim((string)$p['first_name'] . ' ' . (string)$p['last_name']), (string)$p['first_name']);
            Erase::member($p, $why);
            return ['erased' => true, 'id' => $p['public_id'], 'lead' => \KD\Domain\Views::leadRows([Leads::byId((int)$lead['id'])], $ctx->userId())[0]];
        });
    }

    /**
     * POST /api/leads/{id}/export {reason} (re-auth): everything held about one sign-up, decrypted, as a download that
     * is never cached. The reason ("She asked by email on 17 Nov") is kept encrypted with the person, so it goes if
     * they are erased later.
     */
    public static function export(Request $req, Ctx $ctx): Response
    {
        $reason = trim((string)$req->str('reason', true, 200));
        if (mb_strlen($reason) < 3) {
            throw HttpError::validation(['reason' => 'Say why, for the log (for example "She asked by email").']);
        }
        $lead = Leads::find($req->param('id'));
        if ((int)$lead['is_practice'] === 1) {
            throw HttpError::notFound('No such person.');
        }
        $data = Erase::export($lead);
        Audit::record('export', 'lead', (string)$lead['public_id'], null, ['what' => 'person', 'count' => count($data['people'])],
            ['lead_id' => (int)$lead['id'], 'reason' => $reason]);
        $res = Response::json($data);
        $res->headers['Cache-Control'] = 'no-store';
        $res->headers['Content-Disposition'] = 'attachment; filename="lead-desk-' . $lead['public_id'] . '.json"';
        return $res;
    }

    private static function why(array $b): string
    {
        $why = $b['why'] ?? null;
        if (!is_string($why) || !in_array($why, Erase::WHY, true)) {
            throw HttpError::validation(['why' => 'Choose why: asked, retention, duplicate, test or other.']);
        }
        return $why;
    }

    /** The typed confirmation: the name as shown (or, for a family member, their first name alone). */
    private static function confirm(array $b, string $name, ?string $alt = null): void
    {
        $typed = $b['confirm'] ?? null;
        $norm = static fn(string $s): string => Text::nameNorm($s);
        if (!is_string($typed) || $norm($typed) === '' || ($norm($typed) !== $norm($name) && ($alt === null || $norm($typed) !== $norm($alt)))) {
            throw HttpError::validation(['confirm' => 'Type their name exactly as shown to confirm.']);
        }
    }

    /**
     * What Lead Desk can't do itself yet (Claude's half of an erasure is still 🔧): the owner's checklist.
     * @return list<string>
     */
    private static function stillToDo(array $lead): array
    {
        $todo = [];
        if ($lead['sheet_row'] !== null) {
            // Clear, never delete: deleting a row moves every later row up a number (B7).
            $todo[] = 'Clear the cells of row ' . (int)$lead['sheet_row'] . ' of the sign-up sheet (Google Sheets), or ask Claude to. Don\'t delete the row: the rows below would move up.';
        }
        if ($lead['meta_lead_id'] !== null || in_array($lead['source'], ['facebook', 'instagram'], true)) {
            $todo[] = 'Delete the lead in Meta\'s Leads Center (Meta Business Suite › Leads Center).';
        }
        if ((int)Db::val('SELECT COUNT(*) FROM person WHERE lead_id = :l AND dentally_patient_id IS NOT NULL', ['l' => (int)$lead['id']]) > 0) {
            $todo[] = 'They are in Dentally: Dentally\'s own record-keeping rules apply there (patient records are kept). Add a note in Dentally if they asked.';
        }
        $todo[] = 'Delete any WhatsApp chat or email with them on the clinic phone and mailbox, if they asked for everything to go.';
        return $todo;
    }
}
