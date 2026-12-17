<?php

declare(strict_types=1);

namespace App\Ingest;

use App\Domain\Sites\Models\Site;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;

/**
 * Redis Streams de ingesta, particionados por workspace (hub/CLAUDE.md §5):
 * ingest:{shard} con shard = workspace.ch_id % shards, para mantener el orden
 * por espacio de trabajo y contacto.
 *
 * Desde la 0.67.0 (auditoría B4) los eventos del navegador van a su propio stream `ingest:b:{shard}`: una inundación de
 * `/v1/b` con la clave pública de una tienda ya no puede sacar por `MAXLEN` los eventos firmados (pedidos) que el plugin
 * dio por entregados. El stream del servidor no se recorta nunca por largo (solo lo confirmado, `trimAcknowledged`) y,
 * si se atrasa demasiado, `/v1/s` responde 503 para que el plugin reintente (`backlogged`).
 */
final class IngestStream
{
    public function connection(): Connection
    {
        return Redis::connection('ingest');
    }

    public function shards(): int
    {
        return max(1, (int) config('igr.ingest.shards'));
    }

    public function shardFor(int $workspaceChId): int
    {
        return $workspaceChId % $this->shards();
    }

    /** El stream de los eventos firmados (servidor, API e importación) del shard. */
    public function key(int $shard): string
    {
        return config('igr.ingest.stream_prefix').$shard;
    }

    /** El stream de los eventos del navegador (`/v1/b`) del shard. */
    public function browserKey(int $shard): string
    {
        return config('igr.ingest.stream_prefix').'b:'.$shard;
    }

    /**
     * Los dos streams del shard, primero el de los eventos firmados.
     *
     * @return list<string>
     */
    public function keys(int $shard): array
    {
        return [$this->key($shard), $this->browserKey($shard)];
    }

    /**
     * ¿El stream del shard del espacio de trabajo pasó su tope? Entonces la ingesta responde 503 sin escribir (el plugin
     * reintenta; el tracker guarda lo pendiente para la página siguiente) en vez de llenar Redis o borrar lo no leído.
     */
    public function backlogged(int $workspaceChId, bool $browser): bool
    {
        $max = (int) config($browser ? 'igr-public.ingest.browser_backlog' : 'igr-public.ingest.server_backlog');
        if ($max <= 0) {
            return false;
        }
        $shard = $this->shardFor($workspaceChId);

        return (int) $this->connection()->command('xlen', [$browser ? $this->browserKey($shard) : $this->key($shard)]) >= $max;
    }

    /**
     * Agrega los eventos aceptados al stream del workspace del sitio.
     *
     * @param  list<string>  $events  cada evento en JSON
     * @param  array{ip?: string|null, ua?: string|null}  $transit  datos solo en tránsito (navegador)
     * @param  bool  $browser  del tracker (`/v1/b`): a su stream, con tope de largo
     */
    public function push(Site $site, int $workspaceChId, array $events, array $transit = [], bool $browser = false): void
    {
        if ($events === []) {
            return;
        }
        $shard = $this->shardFor($workspaceChId);
        $key = $browser ? $this->browserKey($shard) : $this->key($shard);
        // Solo el del navegador lleva MAXLEN (por si los workers se detienen): los eventos firmados nunca se recortan sin leer.
        $maxLen = $browser ? (int) config('igr.ingest.stream_maxlen') : 0;
        $received = (string) (int) floor(microtime(true) * 1000);
        $base = [
            'ws' => $site->workspace_id,
            'wsc' => (string) $workspaceChId,
            'site' => $site->id,
            'sitec' => (string) $site->ch_id,
            'rcv' => $received,
            'ip' => (string) ($transit['ip'] ?? ''),
            // F1: un user agent de un navegador cabe en 512 caracteres; uno de 1 MB era para llenar Redis.
            'ua' => mb_substr((string) ($transit['ua'] ?? ''), 0, (int) config('igr-public.ingest.user_agent_max', 512)),
        ];

        /** @var \Redis $client */
        $client = $this->connection()->client();
        $pipe = $client->multi(\Redis::PIPELINE);
        foreach ($events as $json) {
            $maxLen > 0 ? $pipe->xAdd($key, '*', $base + ['e' => $json], $maxLen, true) : $pipe->xAdd($key, '*', $base + ['e' => $json]);
        }
        $pipe->exec();
    }

    /**
     * Borra del stream lo que el grupo ya confirmó (XACK no borra): deja desde la entrada
     * pendiente más vieja o, si no hay pendientes, desde la última entregada. Lo que nadie ha
     * leído nunca se toca.
     *
     * @return int entradas borradas (de los dos streams del shard)
     */
    public function trimAcknowledged(int $shard, string $group): int
    {
        $total = 0;
        foreach ($this->keys($shard) as $key) {
            $total += $this->trimKey($key, $group);
        }

        return $total;
    }

    private function trimKey(string $key, string $group): int
    {
        /** @var \Redis $client */
        $client = $this->connection()->client();
        if (! $client->exists($key)) {
            return 0;
        }
        $groups = $client->xInfo('GROUPS', $key);
        if (! is_array($groups) || $groups === []) {
            return 0;
        }
        $threshold = null;
        foreach ($groups as $info) {
            if (! is_array($info)) {
                continue;
            }
            $delivered = (string) ($info['last-delivered-id'] ?? '0-0');
            $threshold = $threshold === null || self::idLess($delivered, $threshold) ? $delivered : $threshold;
        }
        $summary = $client->xPending($key, $group);
        if (is_array($summary) && (int) ($summary[0] ?? 0) > 0 && is_string($summary[1] ?? null)) {
            $oldestPending = $summary[1];
            $threshold = $threshold === null || self::idLess($oldestPending, $threshold) ? $oldestPending : $threshold;
        }
        if ($threshold === null || $threshold === '0-0') {
            return 0;
        }

        return (int) $client->rawCommand('XTRIM', $key, 'MINID', $threshold);
    }

    private static function idLess(string $a, string $b): bool
    {
        [$am, $as] = array_map('intval', explode('-', $a.'-0'));
        [$bm, $bs] = array_map('intval', explode('-', $b.'-0'));

        return $am < $bm || ($am === $bm && $as < $bs);
    }
}
