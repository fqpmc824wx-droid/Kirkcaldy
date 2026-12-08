<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Schema;
use KD\Domain\Activity;
use KD\Domain\Leads;
use KD\Domain\PatientFile;
use KD\Domain\Views;

/** The patient file (V1.2 section E): "Answered" on an open question (E2). */
final class PatientFileController
{
    /**
     * POST /api/leads/{id}/questions/{qid}/answered — closes one open question (a "They asked", a reply read as a
     * question, an imported question). Nothing is deleted: the row is stamped answered_at / answered_by, a short
     * "Question answered" line goes in the history and the audit. 404 not_found when it isn't one of this person's
     * open questions. Returns {lead}.
     */
    public static function answered(Request $req, Ctx $ctx): array
    {
        $uid = $ctx->userId();
        if (!Schema::hasColumn('activity', 'answered_at')) {
            throw new HttpError(503, 'updating', 'Lead Desk is updating. Try again in a minute.', ['retry_after' => 60], ['Retry-After' => '60']);
        }
        $lead = Db::tx(static function () use ($req, $uid) {
            $lead = Leads::find($req->param('id'), true);
            $qid = (string)$req->param('qid');
            if (!PatientFile::answer($lead, $qid, (string)$uid)) {
                throw new HttpError(404, 'not_found', 'That question is already answered or no longer here.');
            }
            Activity::add((int)$lead['id'], 'note', ['meta' => ['label' => 'Question answered', 'answered' => $qid]]);
            Audit::record('question_answered', 'lead', (string)$lead['public_id'], null, ['id' => $qid], ['lead_id' => (int)$lead['id']]);
            return Leads::byId((int)$lead['id']);
        });
        return ['lead' => Views::leadDetail($lead, $uid)['lead']];
    }
}
