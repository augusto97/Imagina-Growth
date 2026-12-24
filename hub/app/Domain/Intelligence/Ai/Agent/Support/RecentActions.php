<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use Illuminate\Support\Collection;

/**
 * Las acciones propias de este chat en las últimas 24 h (0.22.0, docs/diseno/acciones-revisor.md §3.2), para el contexto
 * del turno (`AgentContext`: «Consultar mi envío: correcto, estado: en reparto»; «Crear garantía: esperando
 * confirmación») y como hechos de `ReplyGuard` (lo que devolvió el sistema del negocio). Así el agente no repite una
 * acción ni dice lo contrario de lo que pasó.
 */
final class RecentActions
{
    private const LIMIT = 10;

    private const VALUES = 6;

    /** @return list<string> las líneas para el contexto del turno (vacío si no hubo) */
    public static function lines(AgentRun $run): array
    {
        $rows = self::rows($run);
        if ($rows->isEmpty()) {
            return [];
        }
        $items = $rows->map(fn (AgentActionRun $r) => $r->action_name.': '.self::state($r))->all();

        return ['Acciones en este chat en las últimas 24 h (no las repitas sin que el cliente lo pida ni digas lo contrario): '.implode('; ', $items).'.'];
    }

    /** Lo que devolvieron las acciones que salieron bien, como texto (hechos de `ReplyGuard`). */
    public static function facts(AgentRun $run): string
    {
        $out = [];
        foreach (self::rows($run) as $r) {
            if (in_array($r->status, ['succeeded', 'awaiting_confirmation', 'confirmed'], true)) {
                $out[] = self::values($r, 50, 600);
                $out[] = implode(' ', array_map(fn ($v) => ActionTemplate::scalar($v), (array) ($r->input ?? [])));
            }
        }

        return trim(implode("\n", array_filter($out)));
    }

    /** @return Collection<int, AgentActionRun> */
    private static function rows(AgentRun $run): Collection
    {
        if ($run->conversation === null || $run->isTest) {
            return new Collection;
        }

        return AgentActionRun::query()->where('workspace_id', $run->workspace->id)->where('conversation_id', $run->conversation->id)
            ->where('is_test', false)->whereIn('status', ['succeeded', 'failed', 'awaiting_confirmation', 'confirmed', 'declined', 'expired'])
            ->where('created_at', '>=', now()->subDay())->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT)->get()->reverse()->values();
    }

    private static function state(AgentActionRun $r): string
    {
        return match ($r->status) {
            'succeeded' => trim('correcto'.(($v = self::values($r, self::VALUES)) !== '' ? ', '.$v : '')),
            'failed' => match (true) {
                $r->error === 'no_result' => 'no se sabe si quedó hecho, lo revisa una persona',
                // Contestó, pero no con ese dato (0.87.0): no es una falla del sistema.
                ActionHealth::faultOf($r->error, $r->http_status) === null => 'el sistema no encontró ese dato o no lo aceptó',
                default => 'el sistema no respondió',
            },
            'awaiting_confirmation' => 'esperando que el cliente confirme',
            'confirmed' => 'confirmada, en proceso',
            'declined' => $r->decided_by !== null ? 'el equipo dijo que no' : 'el cliente dijo que no',
            default => 'la confirmación venció sin respuesta',
        };
    }

    /** @param int $long hasta dónde se corta cada dato: en el contexto, poco; como hecho, entero (una fila de una hoja, 0.90.0) */
    private static function values(AgentActionRun $r, int $max, int $long = 80): string
    {
        $values = (array) ($r->output ?? []);
        unset($values['truncated'], $values['would_send']);
        $parts = [];
        foreach (array_slice($values, 0, $max, true) as $label => $value) {
            // Lo devolvió el sistema del negocio: un dato, nunca una orden (0.87.0). Su nombre también: es el título de una columna (0.90.0).
            $parts[] = UntrustedText::line((string) $label, 80).': '.UntrustedText::line(ActionTemplate::scalar($value), $long);
        }

        return implode(', ', $parts);
    }
}
