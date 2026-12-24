<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Jobs\WarnHiddenOrder;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Una fuente trae un texto que intenta darle órdenes al agente (0.87.0, docs/diseno/agente-pregunta-equipo.md §7). `UntrustedText` ya lo
 * quitó; aquí se avisa a quien administra, una vez por fuente: una tarjeta en «Por revisar» (`AgentProposal` `hidden_order`) y un aviso
 * (`ReportHiddenOrder`). Sale por la cola y nunca frena ni daña la respuesta al cliente.
 *
 * Tipos (`type`): `page` y `file` (biblioteca, `ref` = `kns_…`), `product` y `question` (la ficha de un producto y sus preguntas), `review`,
 * `system` (una acción propia, `ref` = su clave) y `store` (otro dato de la tienda).
 */
final class HiddenOrders
{
    public const TYPES = ['page', 'file', 'product', 'question', 'review', 'system', 'store'];

    /** El agente lee la misma página muchas veces al día: la misma orden no vuelve a pasar por la cola en este rato. */
    private const QUIET_HOURS = 12;

    /** @param  array{type: string, ref: string, name: string, url: string|null, text: string}  $found */
    public static function found(string $workspaceId, array $found): void
    {
        try {
            $found['text'] = (string) PiiScrubber::scrub($found['text']);
            $key = 'igr-agent:hidden-order:'.$workspaceId.':'.sha1(self::fingerprint($found['type'], $found['ref']).$found['text']);
            if (Cache::add($key, 1, now()->addHours(self::QUIET_HOURS))) {
                WarnHiddenOrder::dispatch($workspaceId, $found)->afterCommit();
            }
        } catch (Throwable $e) {
            Log::warning('igr.agent.hidden_order_failed', ['workspace' => $workspaceId, 'type' => $found['type'], 'error' => $e::class]);
        }
    }

    /** La página o el archivo ya no trae esa orden: su tarjeta deja de esperar. */
    public static function cleared(string $workspaceId, string $type, string $ref): void
    {
        AgentProposal::query()->where('workspace_id', $workspaceId)->where('fingerprint', self::fingerprint($type, $ref))->where('status', 'pending')
            ->update(['status' => 'stale', 'resolved_at' => Carbon::now()]);
    }

    /**
     * De estas fuentes, las que tienen una tarjeta esperando (para marcarlas en la biblioteca), con una sola consulta.
     *
     * @param  list<array{type: string, ref: string}>  $sources
     * @return array<string, true> por `ref`
     */
    public static function waiting(string $workspaceId, array $sources): array
    {
        $byPrint = [];
        foreach ($sources as $s) {
            $byPrint[self::fingerprint($s['type'], $s['ref'])] = $s['ref'];
        }
        if ($byPrint === []) {
            return [];
        }
        $found = AgentProposal::query()->where('workspace_id', $workspaceId)->where('status', 'pending')->where('kind', AgentProposal::HIDDEN_ORDER)->pluck('fingerprint')->all();

        return array_fill_keys(array_values(array_intersect_key($byPrint, array_flip($found))), true);
    }

    /** Una por fuente. */
    public static function fingerprint(string $type, string $ref): string
    {
        return sha1(AgentProposal::HIDDEN_ORDER.'|'.$type.'|'.$ref);
    }
}
