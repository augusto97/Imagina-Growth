<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Campaigns\Models\Campaign;

/** La aprobación que manda en cada campaña (0.94.0): la última que se pidió, si no se anuló ni se quitó. */
final class CurrentApproval
{
    public static function of(Campaign|string $campaign): ?ApprovalItem
    {
        return self::live([$campaign instanceof Campaign ? (string) $campaign->id : $campaign])[0] ?? null;
    }

    /**
     * @param  list<string>  $campaignIds
     * @return array<string, ApprovalItem> por campaña, con su pedido y sin la copia de lo que se vio (pesa)
     */
    public static function many(array $campaignIds): array
    {
        $out = [];
        foreach (self::live($campaignIds, false) as $item) {
            $out[$item->campaign_id] = $item;
        }

        return $out;
    }

    /**
     * @param  list<string>  $campaignIds
     * @return list<ApprovalItem>
     */
    private static function live(array $campaignIds, bool $seen = true): array
    {
        if ($campaignIds === []) {
            return [];
        }
        $columns = ['id', 'workspace_id', 'request_id', 'campaign_id', 'position', 'status', 'live', 'fingerprint', 'due_at', 'remind_at', 'reminded_at', 'answered_at', 'answered_by', 'answered_name',
            'comment', 'outcome', 'outcome_note', 'changed', 'closed_at', 'previous_id', 'created_at'];

        return array_values(ApprovalItem::query()->with('request')->whereIn('campaign_id', $campaignIds)->where('live', true)
            ->orderBy('created_at')->orderBy('id')->get($seen ? ['*'] : $columns)->all());
    }
}
