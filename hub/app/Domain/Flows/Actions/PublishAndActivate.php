<?php

declare(strict_types=1);

namespace App\Domain\Flows\Actions;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\ThresholdEntry;
use App\Domain\Flows\Support\WaitingForMeta;
use App\Domain\Flows\Triggers\TriggerIndex;
use Illuminate\Support\Facades\DB;

/**
 * «Publicar y activar» en un solo paso (0.84.0, revisiones M16 y U6): prende una que está en borrador o en pausa con cambios. Queda
 * activa o no cambia nada: si falta conectar un canal, no se queda publicada a medias. Si a un borrador solo le falta que Meta apruebe
 * sus mensajes de WhatsApp, queda esperando y se activa solo, como los de la biblioteca (`ActivateWaitingFlows`).
 */
final class PublishAndActivate
{
    public function __construct(
        private readonly SaveFlow $save,
        private readonly PublishFlow $publish,
        private readonly ChangeFlowStatus $status,
        private readonly TriggerIndex $index,
    ) {}

    /**
     * @param  bool|null  $onlyNew  con una cifra: dejar por fuera a quienes ya la cumplen (`ThresholdEntry`)
     * @param  string|null  $waiting  qué hacer con quienes quedaron a medias en la pausa (`ChangeFlowStatus::FINISH`)
     * @param  bool  $migrate  pasar a la versión nueva a quienes van a medias
     * @return bool si quedó activa; `false`, si espera a Meta
     *
     * @throws InvalidFlow
     */
    public function handle(Flow $flow, ?string $userId, ?bool $onlyNew = null, ?string $waiting = null, bool $migrate = false): bool
    {
        if ($flow->status === Flow::ARCHIVED) {
            throw new InvalidFlow(['status' => __('Esta automatización está archivada. Recupérala antes de activarla.')]);
        }
        $graph = ($flow->draftVersion() ?? $flow->currentVersion())->graph ?? [];
        if ($flow->status === Flow::DRAFT && WaitingForMeta::isAllThatIsLeft($flow->workspace_id, $graph, $this->save->issues($flow))) {
            if ($onlyNew !== null) {
                $onlyNew ? ThresholdEntry::skipCurrent($flow) : ThresholdEntry::clear($flow);
            }
            $flow->forceFill(['waiting_since' => $flow->waiting_since ?? now(), 'waiting_reason' => null])->save();

            return false;
        }
        DB::transaction(function () use ($flow, $userId, $onlyNew, $waiting, $migrate): void {
            if ($flow->draftVersion() !== null) {
                $this->publish->handle($flow, $userId, $migrate);
            }
            $this->status->handle($flow->refresh(), Flow::ACTIVE, $waiting, $onlyNew);
            $flow->forceFill(['waiting_since' => null, 'waiting_reason' => null])->save();
        });
        // Otra vez, ya guardado: quien reconstruyó el índice a mitad de camino no la vio.
        $this->index->forget($flow->workspace_id);

        return true;
    }
}
