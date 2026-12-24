<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings\Tips;

use App\Domain\Billing\Consumption\Savings\SavingsPeriod;
use App\Domain\Billing\Consumption\Savings\SavingTip;
use App\Domain\Billing\Consumption\Savings\Tally;
use App\Domain\Messaging\Sending\OpenChatMessage;
use App\Domain\Reports\Queries\ChatResults;
use Illuminate\Database\Query\Builder;

/**
 * Las promociones de las automatizaciones que salieron como plantilla a alguien que había escrito por ese número en las 24 horas anteriores: como
 * mensaje del chat habrían costado menos (0.94.0, `OpenChatMessage`). Solo de los pasos que lo tienen apagado y cuya plantilla cabe. Cuenta como
 * si Meta ya no regalara ningún mensaje del chat en el mes: con los gratis se ahorra más, nunca menos.
 */
final class OpenChat implements SavingTip
{
    /** El paso de la automatización, de la clave del mensaje (`run:{recorrido}:{paso}:{intento}`). */
    private const STEP = "CONCAT(m.flow_id, '|', SUBSTRING_INDEX(SUBSTRING_INDEX(m.idempotency_key, ':', 3), ':', -1))";

    public function find(SavingsPeriod $period): ?array
    {
        $steps = OpenChatSteps::off($period->workspace);
        if ($steps === []) {
            return null;
        }
        // Un aviso cuesta lo mismo de las dos formas: solo las promociones.
        $sent = $period->billed()->where('m.source_type', 'flow')->where('m.kind', 'marketing')->where('m.as_chat', false)->whereIn('m.flow_id', array_keys($steps));
        $rows = $period->totals(self::withOpenChat($sent), self::STEP);
        $tally = new Tally($period->rates);
        $flows = [];
        foreach ($rows as $row) {
            [$flow, $node] = array_pad(explode('|', $row['key'], 2), 2, '');
            if (in_array($node, $steps[$flow]['nodes'] ?? [], true) && $tally->add($row, 'marketing', 'service')) {
                $flows[$flow] = ($flows[$flow] ?? 0) + $row['messages'];
            }
        }
        arsort($flows);

        return $tally->found(['flows' => array_map(fn (string $id): array => [
            'id' => $steps[$id]['flow']->publicId(), 'name' => $steps[$id]['flow']->name, 'messages' => $flows[$id],
            'draft' => $steps[$id]['flow']->draftVersion() !== null, // tiene cambios sin publicar: se prende ahí, con lo demás
        ], array_keys($flows))]);
    }

    /** Solo a quien había escrito por ese número en las 24 horas anteriores, con el mismo margen con que se decide al salir. */
    private static function withOpenChat(Builder $messages): Builder
    {
        $minutes = 24 * 60 - OpenChatMessage::MARGIN_MINUTES;

        return $messages->whereExists(fn (Builder $in) => ChatResults::customerMessage($in->selectRaw('1')->from('messages as i')
            ->whereColumn('i.workspace_id', 'm.workspace_id')->whereColumn('i.contact_id', 'm.contact_id')->whereColumn('i.channel_account_id', 'm.channel_account_id'), 'i')
            ->whereRaw('i.created_at <= COALESCE(m.sent_at, m.created_at)')->whereRaw("i.created_at > COALESCE(m.sent_at, m.created_at) - INTERVAL {$minutes} MINUTE"));
    }
}
