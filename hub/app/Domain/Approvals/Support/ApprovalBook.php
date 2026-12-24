<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Domain\Approvals\Facts\CampaignFacts;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Campaigns\Models\Campaign;

/** Lo que se anota de cada aprobación (0.94.0). En una campaña manda una sola: al anotar otra, la de antes queda para la historia. */
final class ApprovalBook
{
    /**
     * @param  array<string, mixed>  $seen  `SeenCopy`
     * @param  array<string, mixed>  $more
     */
    public static function add(ApprovalRequest $request, Campaign $campaign, CampaignFacts $facts, array $seen, array $more = []): ApprovalItem
    {
        self::retire((string) $campaign->id, replaced: true);

        return ApprovalItem::query()->create(['workspace_id' => $request->workspace_id, 'request_id' => $request->id, 'campaign_id' => $campaign->id,
            'fingerprint' => $facts->fingerprint(), 'seen' => $seen] + $more);
    }

    /**
     * La que mandaba deja de mandar: si esperaba respuesta queda anulada; si ya la tenía, se conserva lo que se respondió.
     *
     * @param  bool  $replaced  llega otro pedido; false = alguien la anuló, y su enlace no lleva a ninguna parte
     */
    public static function retire(string $campaignId, bool $replaced = false): int
    {
        ApprovalItem::query()->where('campaign_id', $campaignId)->where('live', true)->where('status', ApprovalItem::WAITING)
            ->update(['status' => ApprovalItem::CANCELLED, 'closed_at' => now(), 'outcome' => $replaced ? ApprovalItem::REPLACED : null]);

        return ApprovalItem::query()->where('campaign_id', $campaignId)->where('live', true)->update(['live' => false]);
    }

    /**
     * Se borra con la campaña, y con la última también el pedido: el nombre y el contacto de esa persona no se quedan.
     *
     * @param  list<string>  $campaignIds
     */
    public static function forget(array $campaignIds): void
    {
        $requests = ApprovalItem::query()->whereIn('campaign_id', $campaignIds)->distinct()->pluck('request_id')->all();
        ApprovalItem::query()->whereIn('campaign_id', $campaignIds)->delete();
        ApprovalRequest::query()->whereIn('id', $requests)->whereDoesntHave('items')->delete();
    }

    /**
     * Lo que se aprobó, o esperaba respuesta, ya no es lo que hay.
     *
     * @param  array<string, mixed>  $changed  `{parts}` o `{grew}`
     */
    public static function outdate(ApprovalItem $item, array $changed): bool
    {
        $done = ApprovalItem::query()->whereKey($item->id)->where('live', true)->whereIn('status', [ApprovalItem::WAITING, ApprovalItem::APPROVED])
            ->update(['status' => ApprovalItem::OUTDATED, 'changed' => json_encode($changed, JSON_THROW_ON_ERROR), 'closed_at' => now()]) === 1;
        $item->refresh();

        return $done;
    }
}
