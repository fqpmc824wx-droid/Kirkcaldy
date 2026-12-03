<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Actor;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Json;
use KD\Core\Ulid;

/**
 * The Meta things Lead Desk knows about (`meta_asset`), ids and names only. Lead Desk stores and shows only
 * the Kirkcaldy assets (META_INTEGRATION header and 17.24): anything else the token can see is dropped.
 */
final class Assets
{
    public const PAGE_NAME = 'Kirkcaldy Dental & Implant Center';
    /** The real Page is "Kirkcaldy Dental & Implant Clinic", id 1421462957723791 (3 Dec 2026). Matched by id first, then by either name. */
    public const PAGE_ID = '1421462957723791';
    public const PAGE_NAMES = [self::PAGE_NAME, 'Kirkcaldy Dental & Implant Clinic'];

    public static function isKirkcaldyPage(array $p): bool
    {
        $id = $p['id'] ?? null;
        if (!is_string($id) || !preg_match('/^\d{1,32}$/', $id)) {
            return false;
        }
        return $id === self::PAGE_ID || in_array($p['name'] ?? null, self::PAGE_NAMES, true);
    }
    public const AD_ACCOUNT = 'act_1207154818311419';
    public const WAITING_LIST_FORM = '3049644222050365';

    /** @return array<string,mixed>|null */
    public static function get(string $kind, string $externalId): ?array
    {
        return Db::one('SELECT * FROM meta_asset WHERE kind = :k AND external_id = :e', ['k' => $kind, 'e' => $externalId]);
    }

    /** @return array<string,mixed>|null the one known app */
    public static function app(): ?array
    {
        return Db::one("SELECT * FROM meta_asset WHERE kind = 'app' AND app_key = 'main' AND status <> 'off' ORDER BY id DESC LIMIT 1");
    }

    public static function appId(): ?string
    {
        $a = self::app();
        return $a === null ? null : (string)$a['external_id'];
    }

    /** @return array<string,mixed>|null the Kirkcaldy Page (the one page asset not switched off) */
    public static function page(): ?array
    {
        return Db::one("SELECT * FROM meta_asset WHERE kind = 'page' AND status <> 'off' ORDER BY id DESC LIMIT 1");
    }

    /** @return list<array<string,mixed>> the known Page's forms */
    public static function forms(): array
    {
        $p = self::page();
        if ($p === null) {
            return [];
        }
        return Db::all("SELECT * FROM meta_asset WHERE kind = 'lead_form' AND parent_id = :p ORDER BY name, external_id", ['p' => (int)$p['id']]);
    }

    /** @return array<string,mixed>|null a form of the known Page */
    public static function form(string $formId): ?array
    {
        $p = self::page();
        if ($p === null) {
            return null;
        }
        return Db::one("SELECT * FROM meta_asset WHERE kind = 'lead_form' AND external_id = :f AND parent_id = :p", ['f' => $formId, 'p' => (int)$p['id']]);
    }

    /**
     * Insert or update one asset (in the caller's transaction). Not audited here: callers audit the change
     * that matters (meta_assets_set, meta_subscribe).
     * @param array<string,mixed> $cols
     * @return array<string,mixed>
     */
    public static function upsert(string $kind, string $externalId, array $cols = []): array
    {
        if (isset($cols['extra_json']) && is_array($cols['extra_json'])) {
            $cols['extra_json'] = Json::encode($cols['extra_json']);
        }
        if (isset($cols['form_map_json']) && is_array($cols['form_map_json'])) {
            $cols['form_map_json'] = Json::encode($cols['form_map_json']);
        }
        $cur = self::get($kind, $externalId);
        $now = Clock::db();
        if ($cur === null) {
            Db::insert('meta_asset', $cols + [
                'public_id' => Ulid::new(), 'app_key' => 'main', 'kind' => $kind, 'external_id' => $externalId,
                'created_at' => $now, 'updated_at' => $now, 'updated_by' => Actor::current()->tag(),
            ]);
        } elseif ($cols !== []) {
            Db::update('meta_asset', $cols + ['updated_at' => $now, 'updated_by' => Actor::current()->tag()], 'id = :id', ['id' => (int)$cur['id']]);
            Db::exec('UPDATE meta_asset SET version = version + 1 WHERE id = :id', ['id' => (int)$cur['id']]);
        }
        return self::get($kind, $externalId) ?? [];
    }

    /** Timers and lights written by cron and the webhook: a plain update, no version bump, no audit. */
    public static function touch(int $id, array $cols): void
    {
        if ($cols !== []) {
            Db::update('meta_asset', $cols, 'id = :id', ['id' => $id]);
        }
    }

    /** @return array<string,mixed> */
    public static function extra(?array $asset): array
    {
        $j = $asset === null ? null : Json::decode($asset['extra_json'] ?? null);
        return is_array($j) ? $j : [];
    }
}
