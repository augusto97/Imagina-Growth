<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Actions;

use App\Domain\Approvals\Facts\CampaignFacts;
use App\Domain\Approvals\Jobs\SettleApprovals;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalBook;
use App\Domain\Approvals\Support\ApprovalNotices;
use App\Domain\Approvals\Support\ApprovalTimes;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Alguien responde (0.94.0): aprueba una campaña, varias, o pide un cambio. Vale lo que está guardado en ese instante, con la campaña
 * bloqueada: si alguien la cambió después de que la persona la vio, no se aprueba y se le dice. Responder dos veces da lo mismo.
 *
 * Quien aprobó ya no puede desaprobar desde el enlace: la campaña quizá ya va en camino. Se habla con quien la pidió.
 */
final class AnswerApproval
{
    public const DONE = 'done';

    /** Ya tenía respuesta: se le muestra la que hay. */
    public const ALREADY = 'already';

    /** Cambió después de que la vio. */
    public const CHANGED = 'changed';

    /** Venció, se anuló o ya no existe. */
    public const CLOSED = 'closed';

    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  array<string, string>  $seen  cada campaña que aprueba (`approval_items.id`) con la huella de lo que tenía en pantalla
     * @return array<string, string> qué pasó con cada una
     */
    public function approve(Workspace $workspace, ApprovalRequest $request, array $seen, string $name, ?string $userId, string $from): array
    {
        $results = [];
        foreach ($request->items as $item) {
            if (isset($seen[$item->id])) {
                $results[$item->id] = $this->answer($item, $seen[$item->id], ['status' => ApprovalItem::APPROVED], $name, $userId, $from);
            }
        }
        $approved = array_values(array_map(strval(...), array_keys(array_filter($results, fn (string $r): bool => $r === self::DONE))));
        foreach ($approved as $id) {
            $this->audit->handle('campaign.approval_approved', $request->items->firstWhere('id', $id)?->campaign, ['channel' => $request->channel], $workspace->id, userId: $userId);
        }
        if ($approved !== []) {
            SettleApprovals::dispatch($workspace->id, $approved)->afterCommit();
        }

        return $results;
    }

    public function askChange(Workspace $workspace, ApprovalItem $item, string $seen, string $comment, string $name, ?string $userId, string $from): string
    {
        $result = $this->answer($item, $seen, ['status' => ApprovalItem::CHANGES, 'comment' => $comment], $name, $userId, $from);
        if ($result === self::DONE) {
            $this->audit->handle('campaign.approval_changes', $item->campaign, ['channel' => $item->request?->channel], $workspace->id, userId: $userId);
            ApprovalNotices::changes($workspace, $item->refresh());
        }

        return $result;
    }

    /** @param array<string, mixed> $answer */
    private function answer(ApprovalItem $item, string $seen, array $answer, string $name, ?string $userId, string $from): string
    {
        return DB::transaction(function () use ($item, $seen, $answer, $name, $userId, $from): string {
            // Primero la campaña: es la fila que bloquea quien la edita (`CampaignController::update`, `CampaignMessages::save`).
            $campaign = Campaign::query()->lockForUpdate()->find($item->campaign_id);
            $row = ApprovalItem::query()->lockForUpdate()->find($item->id);
            if ($campaign === null || $row === null) {
                return self::CLOSED;
            }
            $row->setRelation('campaign', $campaign);
            if (in_array($row->status, [ApprovalItem::APPROVED, ApprovalItem::CHANGES], true)) {
                return self::ALREADY;
            }
            if ($row->status === ApprovalItem::OUTDATED) {
                return self::CHANGED;
            }
            if ($row->status !== ApprovalItem::WAITING || ! $row->live || ApprovalTimes::isOver($row) || $campaign->status !== Campaign::DRAFT) {
                return self::CLOSED;
            }
            $changed = CampaignFacts::of($campaign)->changedFrom((array) $row->seen['parts']);
            if ($changed !== []) {
                ApprovalBook::outdate($row, ['parts' => $changed]);

                return self::CHANGED;
            }
            // La huella que llega no es la de este pedido: no se aprueba, y lo que esperaba respuesta sigue esperándola.
            if (! hash_equals($row->fingerprint, $seen)) {
                return self::CHANGED;
            }
            $row->forceFill($answer + ['answered_at' => now(), 'answered_by' => $userId, 'answered_name' => $name, 'answered_from' => $from])->save();

            return self::DONE;
        });
    }
}
