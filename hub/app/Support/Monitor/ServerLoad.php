<?php

declare(strict_types=1);

namespace App\Support\Monitor;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * ¿El servidor da abasto? (0.72.0, docs/rendimiento.md §9.6). `growth:monitor` toma una muestra por minuto (procesador,
 * memoria y si las respuestas de la IA hacen fila) y aquí se suman por hora; Plataforma → Instalación avisa con tiempo
 * cuándo conviene uno más grande, antes de que los clientes lo noten. Sin datos de ningún negocio.
 *
 * Las pruebas lo reemplazan con una subclase que cambia `read`.
 */
class ServerLoad
{
    /** Con más de estos minutos al límite en 24 h, el servidor se queda corto. */
    public const LIMIT_MINUTES = 30;

    /** Memoria disponible (en % del total) por debajo de la cual un minuto cuenta como justo. */
    public const LOW_MEMORY_PCT = 8;

    private const HOURS = 24;

    /** Toma la muestra de este minuto y la suma a la hora. Nunca lanza. */
    public function sample(): void
    {
        try {
            $now = $this->read();
            if ($now === null) {
                return;
            }
            $key = self::key(CarbonImmutable::now('UTC'));
            $hour = self::hour(Cache::get($key));
            Cache::put($key, [
                'minutes' => $hour['minutes'] + 1,
                'busy' => $hour['busy'] + (int) ($now['load'] >= $now['cores']),
                'low_memory' => $hour['low_memory'] + (int) ($now['free_pct'] < self::LOW_MEMORY_PCT),
                'waiting' => $hour['waiting'] + (int) $now['ai_waiting'],
                'load_pct' => max($hour['load_pct'], (int) round($now['load'] * 100 / max(1, $now['cores']))),
                'memory_pct' => max($hour['memory_pct'], 100 - $now['free_pct']),
                'cores' => $now['cores'],
                'memory_mb' => $now['memory_mb'],
            ], now()->addHours(self::HOURS + 2));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Las últimas 24 horas sumadas. null si todavía no hay ni una hora de muestras.
     *
     * @return array{minutes: int, busy: int, low_memory: int, waiting: int, load_pct: int, memory_pct: int, cores: int, memory_mb: int}|null
     */
    public function lastDay(): ?array
    {
        $now = CarbonImmutable::now('UTC');
        $total = self::hour(null);
        for ($h = self::HOURS; $h >= 0; $h--) {
            $hour = self::hour(Cache::get(self::key($now->subHours($h))));
            if ($hour['minutes'] === 0) {
                continue;
            }
            foreach (['minutes', 'busy', 'low_memory', 'waiting'] as $sum) {
                $total[$sum] += $hour[$sum];
            }
            foreach (['load_pct', 'memory_pct'] as $top) {
                $total[$top] = max($total[$top], $hour[$top]);
            }
            // Lo que tiene ahora: si se amplió hoy, manda la última hora.
            $total['cores'] = $hour['cores'];
            $total['memory_mb'] = $hour['memory_mb'];
        }

        return $total['minutes'] >= 60 ? $total : null;
    }

    /**
     * Lo de este minuto (Linux). null donde no se puede medir.
     *
     * @return array{load: float, cores: int, free_pct: int, memory_mb: int, ai_waiting: bool}|null
     */
    protected function read(): ?array
    {
        $load = @file_get_contents('/proc/loadavg');
        $memory = @file_get_contents('/proc/meminfo');
        $cpu = @file_get_contents('/proc/cpuinfo');
        if (! is_string($load) || ! is_string($memory) || ! is_string($cpu)
            || preg_match('/^MemTotal:\s+(\d+)/m', $memory, $total) !== 1 || preg_match('/^MemAvailable:\s+(\d+)/m', $memory, $free) !== 1) {
            return null;
        }
        $live = (int) config('igr-queues.ai_live_processes', 1);

        return [
            'load' => (float) $load,
            'cores' => max(1, (int) preg_match_all('/^processor\s*:/m', $cpu)),
            'free_pct' => (int) floor((int) $free[1] * 100 / max(1, (int) $total[1])),
            'memory_mb' => intdiv((int) $total[1], 1024),
            // Más respuestas esperando que la mitad de los procesos que las atienden.
            'ai_waiting' => Queue::connection('redis')->pendingSize('ai:live') > max(1, intdiv($live, 2)),
        ];
    }

    private static function key(CarbonImmutable $at): string
    {
        return 'igr:server-load:'.$at->format('YmdH');
    }

    /** @return array{minutes: int, busy: int, low_memory: int, waiting: int, load_pct: int, memory_pct: int, cores: int, memory_mb: int} */
    private static function hour(mixed $saved): array
    {
        $saved = is_array($saved) ? $saved : [];
        $value = fn (string $key): int => (int) ($saved[$key] ?? 0);

        return ['minutes' => $value('minutes'), 'busy' => $value('busy'), 'low_memory' => $value('low_memory'), 'waiting' => $value('waiting'),
            'load_pct' => $value('load_pct'), 'memory_pct' => $value('memory_pct'), 'cores' => $value('cores'), 'memory_mb' => $value('memory_mb')];
    }
}
