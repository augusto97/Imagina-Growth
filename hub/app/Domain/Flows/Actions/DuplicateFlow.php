<?php

declare(strict_types=1);

namespace App\Domain\Flows\Actions;

use App\Domain\Flows\Models\Flow;
use Illuminate\Support\Facades\DB;

/**
 * «Duplicar» (0.81.0): una copia en borrador de lo que se está editando (los pasos, el disparador, la meta y las reglas).
 * Nace apagada y sin publicar. No lleva `template_key` (la estrategia de la original no la cuenta como suya) ni la URL del
 * webhook de entrada (la copia tiene la propia).
 */
final class DuplicateFlow
{
    public function __construct(private readonly SaveFlow $save) {}

    public function handle(Flow $flow, ?string $userId = null): Flow
    {
        return DB::transaction(function () use ($flow, $userId): Flow {
            $suffix = ' '.__('(copia)');
            $copy = Flow::query()->create($flow->editing() + [
                'workspace_id' => $flow->workspace_id,
                'name' => mb_substr($flow->name, 0, 160 - mb_strlen($suffix)).$suffix,
                'description' => $flow->description,
                'status' => Flow::DRAFT,
                'holdout_pct' => $flow->holdout_pct,
                'created_by' => $userId,
            ]);
            $this->save->saveDraft($copy, (array) (($flow->draftVersion() ?? $flow->currentVersion())->graph ?? SaveFlow::emptyGraph()));

            return $copy;
        });
    }
}
