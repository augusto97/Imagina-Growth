<?php

declare(strict_types=1);

namespace App\Domain\Approvals;

use App\Domain\Approvals\Facts\CampaignFacts;
use App\Domain\Approvals\Facts\Growth;
use App\Domain\Approvals\Facts\SeenCopy;
use App\Domain\Approvals\Facts\SeenWords;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalBook;
use App\Domain\Approvals\Support\ApprovalNotices;
use App\Domain\Approvals\Support\ApprovalRule;
use App\Domain\Approvals\Support\Approver;
use App\Domain\Approvals\Support\CurrentApproval;
use App\Domain\Campaigns\Actions\ApproveCampaign;
use App\Domain\Campaigns\Actions\ReviewCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **La** puerta de una campaña que necesita aprobación (0.94.0, docs/diseno/para-la-agencia.md §3). Se pregunta en los tres lugares por los que
 * una campaña puede salir, así que vale para el panel, la API, lo que arma la IA y lo que se programa solo:
 *
 * - `check`, al programarla, al enviarla ya o al dejarla esperando a Meta (`ApproveCampaign`, `WaitForMetaApproval`);
 * - `leaves`, justo antes de armar la lista (`CampaignSender`), cuando nada se puede cambiar sin volver a empezar;
 * - `recheck`, en cuanto cambia algo de lo que se vio (`Listeners\WatchCampaign`), para que quien la pidió se entere ya y no a la hora de salir.
 *
 * Lo que se aprobó es una copia con su huella (`CampaignFacts`): si no es igual, no sale. Sin la regla prendida y sin un pedido, nada cambia.
 */
final class ApprovalGate
{
    /** Cambió a quién va o qué dice: las cifras de la revisión son de antes, y la próxima vez que se pida se calculan otra vez. */
    private const STALE = ['compliance_check' => null, 'cost_estimate' => null];

    /** Lista para salir y sin haber salido: también la que alguien puso en pausa antes de su hora. */
    private const UNSENT = [Campaign::SCHEDULED, Campaign::PREPARING, Campaign::AWAITING_META, Campaign::PAUSED];

    public function __construct(private readonly SeenCopy $copy, private readonly ReviewCampaign $review, private readonly RecordAuditLog $audit) {}

    /**
     * ¿Se puede programar? Lanza el motivo en palabras si le falta la aprobación.
     *
     * @param  bool  $auto  la programa el hub porque Meta aprobó su mensaje
     * @return bool true si quien la programa es quien aprueba: es la misma aprobación y queda anotada (`sign`)
     */
    public function check(Workspace $workspace, Campaign $campaign, ?string $userId, bool $auto = false): bool
    {
        $item = CurrentApproval::of($campaign);
        // La que esperaba a Meta sin un pedido es de antes de prender la regla: sigue como estaba.
        if ($item === null && ($auto || ! ApprovalRule::required($workspace))) {
            return false;
        }
        if ($item !== null && $item->status === ApprovalItem::APPROVED && ! $this->changed($campaign, $item)) {
            if ($auto && $campaign->send_mode !== 'now' && $campaign->send_at !== null && $campaign->send_at->isPast()) {
                throw self::refuse(__('Meta aprobó el mensaje después de la fecha que aprobó :name. Elige otra fecha y pídele la aprobación otra vez.', ['name' => self::who($item)]));
            }

            return false;
        }
        if (! $auto && $userId !== null && ApprovalRule::answers($workspace, $item?->request, $userId)) {
            // Aprueba lo que tiene en la revisión: si alguien la cambió después, primero la vuelve a ver.
            if ($campaign->compliance_check === null) {
                throw self::refuse(ApproveCampaign::changedMessage());
            }

            return true;
        }
        throw self::refuse(self::reason($workspace, $item));
    }

    /** Quien la programa es quien aprueba (0.94.0): queda igual que si hubiera respondido un enlace, con lo que vio en la revisión. */
    public function sign(Workspace $workspace, Campaign $campaign, string $userId): void
    {
        $name = (string) User::query()->whereKey($userId)->value('name');
        DB::transaction(function () use ($workspace, $campaign, $userId, $name): void {
            Campaign::query()->whereKey($campaign->id)->lockForUpdate()->first();
            $facts = CampaignFacts::of($campaign);
            $request = ApprovalRequest::query()->create(['workspace_id' => $workspace->id, 'requested_by' => $userId, 'channel' => ApprovalRequest::PANEL, 'approver_id' => $userId, 'approver_name' => $name]);
            ApprovalBook::add($request, $campaign, $facts, $this->copy->handle($workspace, $campaign, $facts), [
                'status' => ApprovalItem::APPROVED, 'answered_at' => now(), 'answered_by' => $userId, 'answered_name' => $name, 'outcome' => ApprovalItem::SCHEDULED,
            ]);
        });
    }

    /**
     * Lo último antes de salir: es lo que se aprobó y no son muchas personas más. Si no, vuelve a borrador y se avisa.
     *
     * @return bool false si no sale
     */
    public function leaves(Workspace $workspace, Campaign $campaign): bool
    {
        $item = CurrentApproval::of($campaign);
        if ($item === null) {
            return true;
        }
        $changed = $item->status === ApprovalItem::APPROVED ? CampaignFacts::of($campaign)->changedFrom((array) $item->seen['parts']) : null;
        if ($changed === []) {
            $seen = $item->seen;
            $now = $this->review->handle($workspace, $campaign);
            $grew = Growth::of(
                ['people' => $seen['people'] ?? null, 'cost' => ($seen['cost']['unpriced'] ?? true) ? null : (float) $seen['cost']['usd']],
                ['people' => (int) $now['compliance']['will_receive'], 'cost' => $now['cost']['unpriced'] ? null : (float) $now['cost']['total_usd']],
            );
            if ($grew === null) {
                return true;
            }
            $this->back($workspace, $campaign, $item, ['grew' => $grew]);

            return false;
        }
        $this->back($workspace, $campaign, $item, $changed === null ? null : ['parts' => $changed]);

        return false;
    }

    /** Cambió algo que quizá alguien ya vio: si es así, la aprobación deja de valer en ese momento. */
    public function recheck(Workspace $workspace, Campaign $campaign, ?string $byUserId): void
    {
        $item = CurrentApproval::of($campaign);
        if ($item === null || ! in_array($item->status, [ApprovalItem::WAITING, ApprovalItem::APPROVED], true)
            || ! in_array($campaign->status, [Campaign::DRAFT, ...self::UNSENT], true)) {
            return;
        }
        $changed = CampaignFacts::of($campaign)->changedFrom((array) $item->seen['parts']);
        if ($changed === []) {
            return;
        }
        if ($campaign->status !== Campaign::DRAFT) {
            $this->back($workspace, $campaign, $item, ['parts' => $changed]);
        } elseif (ApprovalBook::outdate($item, ['parts' => $changed])) {
            Campaign::query()->whereKey($campaign->id)->update(self::STALE);
            $this->audit->handle('campaign.approval_outdated', $campaign, ['parts' => $changed], $workspace->id, userId: $byUserId);
            // Quien la acaba de cambiar ya lo ve en la pantalla.
            ApprovalNotices::outdated($workspace, $campaign, $item, exceptUserId: $byUserId);
        }
    }

    /** ¿Ya no es lo que se aprobó? Queda anotado. */
    private function changed(Campaign $campaign, ApprovalItem $item): bool
    {
        $changed = CampaignFacts::of($campaign)->changedFrom((array) $item->seen['parts']);
        if ($changed !== []) {
            ApprovalBook::outdate($item, ['parts' => $changed]);
        }

        return $changed !== [];
    }

    /**
     * La campaña vuelve a borrador porque lo que iba a salir no es lo que se aprobó.
     *
     * @param  array<string, mixed>|null  $changed
     */
    private function back(Workspace $workspace, Campaign $campaign, ApprovalItem $item, ?array $changed): void
    {
        // Lo decide la base: si en ese instante empezó a salir, no vuelve a borrador una a medio enviar.
        $back = Campaign::query()->whereKey($campaign->id)->whereNull('started_at')->whereIn('status', self::UNSENT)
            ->update(['status' => Campaign::DRAFT, 'meta_wait' => null, 'updated_at' => now()] + (isset($changed['parts']) ? self::STALE : []));
        $campaign->refresh();
        if ($back !== 1) {
            return;
        }
        if ($changed !== null) {
            ApprovalBook::outdate($item, $changed);
        }
        $this->audit->handle('campaign.approval_outdated', $campaign, ($changed ?? []) + ['back_to_draft' => true], $workspace->id);
        ApprovalNotices::outdated($workspace, $campaign, $item, stopped: true);
    }

    /** Lo que le falta, dicho para quien la quiso programar. */
    public static function reason(Workspace $workspace, ?ApprovalItem $item): string
    {
        if ($item === null) {
            $names = array_slice(ApprovalRule::names($workspace), 0, 3);

            return $names === [] ? __('En este negocio toda campaña necesita aprobación antes de salir. Pídela desde la revisión.')
                : __('En este negocio toda campaña necesita aprobación antes de salir. Pídesela a :names.', ['names' => implode(' '.__('o a').' ', $names)]);
        }
        $name = self::who($item);

        return match ($item->status) {
            ApprovalItem::WAITING => __('Falta que :name la apruebe. Si ya no hace falta, anula el pedido.', ['name' => $name]),
            ApprovalItem::CHANGES => __(':name pidió un cambio antes de aprobarla: «:comment». Hazlo y pídela otra vez.', ['name' => $name, 'comment' => (string) $item->comment]),
            ApprovalItem::EXPIRED => __(':name no alcanzó a aprobarla. Pídela otra vez con una fecha nueva.', ['name' => $name]),
            default => self::outdatedReason($item, $name),
        };
    }

    private static function outdatedReason(ApprovalItem $item, string $name): string
    {
        $grew = $item->changed['grew'] ?? null;

        return match (true) {
            is_array($grew) => __('Ahora son muchas más personas, o cuesta mucho más, de lo que aprobó :name. Pídela otra vez.', ['name' => $name]),
            $item->answered_at !== null => __('Después de que :name la aprobó cambió :what. Pídela otra vez.', ['name' => $name, 'what' => SeenWords::parts((array) ($item->changed['parts'] ?? []))]),
            default => __('Después de pedírsela a :name cambió :what. Pídela otra vez.', ['name' => $name, 'what' => SeenWords::parts((array) ($item->changed['parts'] ?? []))]),
        };
    }

    /** Quien respondió o, si nadie lo ha hecho, a quien se le pidió. */
    private static function who(ApprovalItem $item): string
    {
        return Approver::first($item->answered_name ?? $item->request?->approver_name);
    }

    private static function refuse(string $why): ValidationException
    {
        return ValidationException::withMessages(['approval' => $why]);
    }
}
