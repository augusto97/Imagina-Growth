<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Borra varios eventos de un calendario a la vez (0.77.0), con un tope de tiempo: corre mientras la persona espera. */
final class EventPool
{
    /** Graph atiende hasta 4 peticiones a la vez por buzón (https://learn.microsoft.com/graph/throttling-limits). */
    private const AT_ONCE = 4;

    private const SECONDS = 12;

    /**
     * @param  list<string>  $urls  la dirección de cada evento
     * @return int cuántos ya no están
     */
    public static function delete(string $token, array $urls): int
    {
        $until = microtime(true) + self::SECONDS;
        $gone = 0;
        foreach (array_chunk($urls, self::AT_ONCE) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(fn (string $url) => $pool->withToken($token)->timeout(6)->delete($url), $chunk));
            $done = count(array_filter($responses, fn ($r) => $r instanceof Response && ($r->successful() || in_array($r->status(), [404, 410], true))));
            $gone += $done;
            // Si no salió ninguno (sin permiso, caído) o se acabó el tiempo, lo demás se queda en ese calendario.
            if ($done === 0 || microtime(true) > $until) {
                break;
            }
        }

        return $gone;
    }
}
