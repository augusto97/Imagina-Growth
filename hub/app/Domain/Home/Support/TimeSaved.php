<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * «Tiempo que te ahorró la IA» creíble (0.33.0, R10): cada respuesta de la IA vale lo que tarda **tu** equipo en
 * responder un mensaje cuando está en el chat, medido con sus respuestas de los últimos 90 días; no un minuto fijo.
 *
 * El ritmo es la mediana del tiempo entre el mensaje anterior del chat (del cliente o del mismo equipo) y cada respuesta
 * de una persona desde la bandeja (las últimas `MAX_ROWS`), solo cuando ese tiempo es de menos de `ACTIVE_GAP_MINUTES`
 * (la persona estaba atendiendo, no volvió al otro día). Sin la IA, las respuestas automáticas de bienvenida y ausencia
 * ni los envíos que fallaron. Con menos de `MIN_SAMPLES` respuestas no se mide: se usa el supuesto conservador de `FALLBACK_MINUTES` y se
 * dice que es un supuesto. Entre `MIN_MINUTES` y `MAX_MINUTES` para que un equipo muy lento o muy rápido no dispare la
 * cifra. Va en caché por espacio de trabajo unas horas: es la misma cifra en el Inicio, los informes y la agencia.
 */
final class TimeSaved
{
    public const FALLBACK_MINUTES = 1.0;

    public const MIN_SAMPLES = 20;

    public const WINDOW_DAYS = 90;

    public const ACTIVE_GAP_MINUTES = 15;

    public const MIN_MINUTES = 0.5;

    public const MAX_MINUTES = 5.0;

    /** Las respuestas más recientes que se miden (suficientes para una mediana estable sin leer todo el historial). */
    private const MAX_ROWS = 2000;

    private const CACHE_HOURS = 6;

    /** Quienes firman mensajes de la bandeja sin ser una persona del equipo. */
    private const NOT_A_PERSON = ['ai', 'system', 'api', AutoReply::ACTOR];

    /**
     * Minutos por respuesta y de dónde salen (`measured`: con las respuestas del equipo; si no, el supuesto).
     *
     * @return array{minutes: float, measured: bool, samples: int}
     */
    public static function pace(string $workspaceId): array
    {
        /** @var array{minutes: float, measured: bool, samples: int} */
        return Cache::remember('igr:time-saved:'.$workspaceId, now()->addHours(self::CACHE_HOURS), fn (): array => self::measure($workspaceId));
    }

    /** Los minutos que ahorró la IA con estas respuestas, redondeados. */
    public static function minutes(string $workspaceId, int $replies): int
    {
        return (int) round($replies * self::pace($workspaceId)['minutes']);
    }

    /** @return array{minutes: float, measured: bool, samples: int} */
    public static function measure(string $workspaceId): array
    {
        $gaps = self::gaps($workspaceId);
        if (count($gaps) < self::MIN_SAMPLES) {
            return ['minutes' => self::FALLBACK_MINUTES, 'measured' => false, 'samples' => count($gaps)];
        }
        sort($gaps);
        $n = count($gaps);
        $median = $n % 2 === 1 ? $gaps[intdiv($n, 2)] : ($gaps[$n / 2 - 1] + $gaps[$n / 2]) / 2;
        $minutes = max(self::MIN_MINUTES, min(self::MAX_MINUTES, $median / 60));

        return ['minutes' => round($minutes, 1), 'measured' => true, 'samples' => $n];
    }

    /**
     * Segundos entre el mensaje anterior del chat y cada respuesta de una persona, solo los de alguien que estaba atendiendo.
     * Una respuesta de una persona es un mensaje de la bandeja cuyo evento `message` lo firmó alguien del equipo (no la IA,
     * ni el sistema, ni la bienvenida o la ausencia automáticas).
     *
     * @return list<int>
     */
    private static function gaps(string $workspaceId): array
    {
        $since = CarbonImmutable::now()->subDays(self::WINDOW_DAYS)->utc();
        $ids = [];
        foreach (DB::table('conversation_events')->where('workspace_id', $workspaceId)->where('kind', 'message')
            ->whereNotIn('actor', self::NOT_A_PERSON)->where('created_at', '>=', $since)
            ->orderByDesc('created_at')->limit(self::MAX_ROWS)->pluck('data') as $data) {
            $id = PrefixedId::decode(Message::ID_PREFIX, (string) (json_decode((string) $data, true)['message'] ?? ''));
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        $max = self::ACTIVE_GAP_MINUTES * 60;
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $rows = DB::table('messages as m')
                ->where('m.workspace_id', $workspaceId)->whereIn('m.id', $chunk)->where('m.direction', 'out')->whereNotNull('m.conversation_id')
                ->whereNotIn('m.status', ['failed', 'denied', 'skipped'])
                ->selectRaw('TIMESTAMPDIFF(SECOND, (SELECT MAX(p.created_at) FROM messages p WHERE p.workspace_id = m.workspace_id AND p.conversation_id = m.conversation_id AND p.created_at < m.created_at), m.created_at) AS gap')
                ->pluck('gap');
            foreach ($rows as $gap) {
                if ($gap !== null && (int) $gap > 0 && (int) $gap <= $max) {
                    $out[] = (int) $gap;
                }
            }
        }

        return $out;
    }
}
