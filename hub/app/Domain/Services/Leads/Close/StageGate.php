<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\PastSale;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El paso de una etapa a otra cuando lo da una persona (0.92.0, docs/diseno/venta-en-el-chat.md §3): guarda lo que confirmó y, si a la etapa le
 * falta un dato, no la deja pasar (`StageNeedsData`) sin que lo escriba o diga que la mueve sin eso. Solo lo llama `ChangeLeadStage`, y
 * solo con `by: user`: un pago, un pedido, una automatización, la IA, la API y una importación mueven igual, y lo que falte queda señalado.
 *
 * Se pregunta al **entrar** a la etapa: hacia adelante en su embudo, al llegar de otro embudo o al volver de perdido. No al devolverla, al
 * sacarla de ganado, al perderla ni al deshacer.
 *
 * @phpstan-import-type Change from StageFill
 */
final class StageGate
{
    /**
     * @param  array{key: string, label: string, kind: string}  $stage
     * @return array{filled: list<string>, without: list<string>, undo: list<Change>}
     */
    public static function pass(Workspace $workspace, Lead $lead, LeadPipeline $pipeline, array $stage, string $actor, bool $moved, bool $priced, ?StageFill $fill): array
    {
        $none = ['filled' => [], 'without' => [], 'undo' => []];
        $asks = StageAsks::for($pipeline, $stage['key']);
        $stays = $lead->stage === $stage['key'] && ! $moved;
        if ($asks === [] || ($stays && $fill?->values === null)) {
            return $none;
        }
        if ($fill?->without !== null) {
            return ['without' => $fill->without] + $none; // ya se revisó con los demás
        }
        $data = AskedData::for($workspace, [$lead]);
        $done = $fill?->values !== null ? $fill->apply($workspace, $lead, $asks, $data, $actor) : ['filled' => [], 'undo' => []];
        if ($stays || ! self::enters($lead, $pipeline, $stage, $moved)) {
            return $done + $none;
        }
        if ($priced || ($stage['kind'] === 'won' && PastSale::paidByLinks($lead) !== null)) {
            $asks = array_values(array_filter($asks, fn (array $a) => $a['field'] !== 'value')); // vale lo del pedido o lo que ya pagó
        }
        $anyway = $fill !== null && $fill->anyway;
        $gaps = $data->gaps($lead, $asks, $anyway || $fill?->values !== null);
        if ($gaps !== [] && ! $anyway) {
            throw new StageNeedsData($stage, $gaps);
        }

        return ['without' => array_map(fn (array $f) => $f['label'], $gaps)] + $done + $none;
    }

    /**
     * @param  array{key: string, label: string, kind: string}  $stage
     */
    public static function enters(Lead $lead, LeadPipeline $pipeline, array $stage, bool $moved): bool
    {
        if ($stage['kind'] === 'lost' || $lead->won_at !== null) {
            return false;
        }
        if ($moved || $lead->lost_at !== null || $stage['kind'] === 'won') {
            return true;
        }
        $keys = array_column($pipeline->stages, 'key');
        $from = array_search($lead->stage, $keys, true);

        return $from === false || (int) array_search($stage['key'], $keys, true) > $from;
    }
}
