<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\FlowChannels;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * GET channels/{channel}/usage — lo que deja de enviar si se desconecta (0.78.0): las automatizaciones activas que se quedan
 * sin canal y las campañas por salir o a medias. Si queda otra cuenta que las pueda enviar, no se listan.
 */
final class ChannelUsageController
{
    public function __invoke(string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = ChannelAccount::findByPublicId($channel) ?? abort(404);
        $now = FlowChannels::connected();
        $after = FlowChannels::connected($account);

        $flows = Flow::query()->where('status', Flow::ACTIVE)->whereNotNull('current_version_id')->orderBy('name')->get(['id', 'name', 'current_version_id']);
        $graphs = FlowVersion::query()->whereIn('id', $flows->pluck('current_version_id'))->get(['id', 'graph'])->keyBy('id');
        $stops = $flows->filter(function (Flow $f) use ($graphs, $now, $after): bool {
            $graph = $graphs->get((string) $f->current_version_id)?->graph;

            return array_diff($after->missing($graph), $now->missing($graph)) !== [];
        });

        $campaigns = Campaign::query()->where('channel', $account->channel->value)
            ->whereIn('status', [Campaign::SCHEDULED, Campaign::PREPARING, Campaign::SENDING, Campaign::PAUSED, Campaign::AWAITING_META])
            ->where(function ($q) use ($account, $after): void {
                $q->where('channel_account_id', $account->id);
                if (! $after->has($account->channel->value)) {
                    $q->orWhereNull('channel_account_id');
                }
            })->orderBy('name')->get(['id', 'name']);

        return response()->json([
            'flows' => $stops->map(fn (Flow $f): array => ['id' => $f->publicId(), 'name' => $f->name])->values(),
            'campaigns' => $campaigns->map(fn (Campaign $c): array => ['id' => $c->publicId(), 'name' => $c->name])->values(),
        ]);
    }
}
