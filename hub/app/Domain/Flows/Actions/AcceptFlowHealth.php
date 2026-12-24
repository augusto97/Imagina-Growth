<?php

declare(strict_types=1);

namespace App\Domain\Flows\Actions;

use App\Domain\Flows\Health\FlowHealth;
use App\Domain\Flows\Health\FlowHealthNotices;
use App\Domain\Flows\Health\FlowSilence;
use App\Domain\Flows\Health\TriggerKind;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * «Es normal» (0.89.0, docs/diseno/se-mantiene-solo.md §3.2): alguien del negocio dice que esa pausa no es una falla. Se quita el aviso y no se
 * insiste hasta que vuelva a entrar alguien; ahí se vigila otra vez. Vale para todas las que dependen de lo mismo, también las que todavía no
 * se habían dado por paradas: si la tienda cerró por vacaciones, no se pregunta una vez por cada una.
 */
final class AcceptFlowHealth
{
    public function __construct(private readonly FlowHealthNotices $notices, private readonly RecordAuditLog $audit) {}

    /** @return int cuántas quedaron marcadas; 0 si ya no hay nada que aceptar */
    public function handle(Workspace $workspace, Flow $flow, ?string $userId): int
    {
        $check = FlowHealthCheck::query()->find($flow->id);
        if ($check === null || ! FlowHealth::canAccept($check)) {
            return 0;
        }
        $now = CarbonImmutable::now();
        $flows = Flow::query()->where('status', Flow::ACTIVE)->get()->keyBy('id');
        $same = $check->shared_key === null ? new Collection([$check]) : FlowHealthCheck::query()->get()
            ->filter(fn (FlowHealthCheck $c): bool => $c->shared_key === $check->shared_key || self::dependsOn($check, $flows->get($c->flow_id)));
        foreach ($same as $row) {
            if ($row->state === FlowHealth::STOPPED) {
                $last = $row->facts['last'] ?? null;
                $recent = is_string($last) && CarbonImmutable::parse($last)->gte($now->subDays(FlowHealth::RECENT_DAYS));
                $row->fill(['state' => $recent ? FlowHealth::WORKING : FlowHealth::WAITING, 'cause' => null, 'shared_key' => null, 'alarm' => false, 'noticed_at' => null, 'notice_id' => null,
                    'facts' => array_intersect_key((array) $row->facts, ['last' => 1, 'never' => 1]) + ['normal' => true]]);
            }
            $row->fill(['normal_since' => $now, 'normal_by' => $userId])->save();
        }
        $this->notices->handle($workspace, $now);
        $this->audit->handle('flow.health_accepted', $flow, $same->count() > 1 ? ['count' => $same->count()] : [], workspaceId: $workspace->id, userId: $userId);

        return $same->count();
    }

    /** ¿Esa otra se quedaría sin nadie por lo mismo? Con el negocio quieto, todas las que empiezan cuando pasa algo. */
    private static function dependsOn(FlowHealthCheck $check, ?Flow $flow): bool
    {
        return $flow !== null && ($flow->trigger['type'] ?? null) === 'event'
            && ($check->shared_key === FlowSilence::QUIET || $check->shared_key === TriggerKind::shared((string) $flow->triggerEvent()));
    }
}
