<?php

declare(strict_types=1);

namespace App\Domain\Flows\Actions;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\WaitingForMeta;
use App\Domain\Strategies\Support\StrategyCache;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Activa los flujos que esperaban que Meta aprobara sus textos de WhatsApp (0.28.0, revisión M1). Un flujo espera
 * (`flows.waiting_since`) cuando se prendió desde una estrategia o la biblioteca con textos recién enviados a revisión.
 * Cuando todos quedan aprobados, se publica y se activa solo; si Meta rechaza uno (o falta otra cosa), sigue esperando
 * con el motivo en palabras (`waiting_reason`) hasta que se corrija. Lo llama `ActivateWaitingFlowsJob` cuando cambia el
 * estado de una plantilla de WhatsApp y, de respaldo, cada hora.
 */
final class ActivateWaitingFlows
{
    public function __construct(
        private readonly SaveFlow $save,
        private readonly PublishFlow $publish,
        private readonly ChangeFlowStatus $status,
        private readonly CurrentWorkspace $current,
        private readonly RecordAuditLog $audit,
    ) {}

    /** @return int cuántos flujos quedaron activos */
    public function handle(Workspace $workspace): int
    {
        return $this->current->run($workspace, function () use ($workspace): int {
            $activated = 0;
            $flows = Flow::query()->where('status', Flow::DRAFT)->whereNotNull('waiting_since')->orderBy('waiting_since')->get();
            foreach ($flows as $flow) {
                if ($this->try($workspace, $flow)) {
                    $activated++;
                }
            }
            if ($flows->isNotEmpty()) {
                StrategyCache::bump($workspace->id);
            }

            return $activated;
        });
    }

    private function try(Workspace $workspace, Flow $flow): bool
    {
        $version = $flow->draftVersion() ?? $flow->currentVersion();
        $check = WaitingForMeta::check($workspace->id, $version->graph ?? []);
        if ($check['blocked'] !== []) {
            return $this->wait($flow, $check['blocked'][0]);
        }
        if ($check['pending'] !== []) {
            return $this->wait($flow, null);
        }
        $issues = $this->save->issues($flow);
        if ($issues !== []) {
            $first = array_values($issues)[0] ?? [];

            return $this->wait($flow, (string) (is_array($first) ? ($first[0] ?? '') : $first) ?: __('La automatización tiene pasos por completar.'));
        }
        try {
            if ($flow->draftVersion() !== null) {
                $this->publish->handle($flow, null);
            }
            $this->status->handle($flow->refresh(), Flow::ACTIVE);
        } catch (InvalidFlow $e) {
            return $this->wait($flow, $e->getMessage());
        }
        $flow->refresh()->forceFill(['waiting_since' => null, 'waiting_reason' => null])->save();
        $this->audit->handle('flow.activated_after_approval', $flow, ['name' => $flow->name, 'template_key' => $flow->template_key], $workspace->id);

        return true;
    }

    private function wait(Flow $flow, ?string $reason): bool
    {
        $reason = $reason === null ? null : mb_substr($reason, 0, 500);
        if ($flow->waiting_reason !== $reason) {
            $flow->forceFill(['waiting_reason' => $reason])->save();
        }

        return false;
    }
}
