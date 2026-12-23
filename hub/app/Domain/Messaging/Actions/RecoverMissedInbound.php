<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Messaging\Channels\Drivers\ImaginaWhatsDriver;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsClient;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trae de Imagina Whats lo que escribieron los clientes y no llegó por el aviso (0.77.0): el número estuvo desconectado, el
 * aviso (webhook) se apagó o se perdió uno (`GET /messages`, permiso `wa.read`). Lo que ya está no se repite: la clave es el ID
 * del mensaje en Imagina Whats.
 *
 * - Lo de los últimos `FRESH_MINUTES` se deja para la próxima vuelta: su aviso puede venir en camino.
 * - Lo que ya es viejo (`isOld`) entra al chat con su hora real, sin leer y esperando respuesta, y no despierta a la IA, a las
 *   automatizaciones ni a los mensajes automáticos: contestar de madrugada lo de ayer confunde. También si lo trae el aviso.
 * - `inbound_synced_at` avanza solo con el número conectado. Al volver de una caída se sigue mirando desde que empezó durante
 *   dos horas, porque el celular tarda en entregar lo atrasado.
 */
final class RecoverMissedInbound
{
    public const FRESH_MINUTES = 10;

    /** Lo que se vuelve a mirar en cada vuelta. */
    private const OVERLAP_MINUTES = 20;

    private const MAX_PAGES = 20;

    public function __construct(private readonly InboundHandler $inbound) {}

    /** ¿Es tan viejo que contestarlo solo confundiría? */
    public static function isOld(CarbonImmutable $at): bool
    {
        return $at->lessThan(CarbonImmutable::now()->subMinutes(max(1, (int) config('igr-messaging.imagina_whats.old_after_minutes', 60))));
    }

    /** El número volvió: se busca desde la última vez que se vio conectado. */
    public static function cameBack(ChannelAccount $account): void
    {
        Cache::put(self::backKey($account), self::from($account)->getTimestamp(), now()->addHours(2));
    }

    /** Corre con el espacio de trabajo activo y el número conectado. Devuelve cuántos mensajes entraron. */
    public function handle(ChannelAccount $account, ImaginaWhatsClient $client): int
    {
        $now = CarbonImmutable::now();
        $since = self::from($account)->subMinutes(self::OVERLAP_MINUTES);
        $back = Cache::get(self::backKey($account));
        if (is_numeric($back)) {
            $since = $since->min(CarbonImmutable::createFromTimestamp((int) $back)->subMinutes(self::OVERLAP_MINUTES));
        }
        $rows = [];
        $cursor = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $result = $client->messagesPage(['direction' => 'in', 'since' => $since->toIso8601String(), 'limit' => 100], $cursor);
            array_push($rows, ...$result['rows']);
            $cursor = $result['next'];
            if ($cursor === null || $result['rows'] === []) {
                break;
            }
        }
        if ($page >= self::MAX_PAGES) {
            Log::warning('igr.imagina_whats.recover_truncated', ['account' => $account->id]);
        }
        $ids = array_values(array_unique(array_map(fn (array $r): string => is_scalar($r['id'] ?? null) ? (string) $r['id'] : '', $rows)));
        $known = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $known += array_flip(Message::query()->where('channel_account_id', $account->id)->where('direction', 'in')->whereIn('provider_message_id', $chunk)->pluck('provider_message_id')->all());
        }
        $count = 0;
        // Del más viejo al más nuevo, para que el chat quede en orden.
        foreach (array_reverse($rows) as $row) {
            $in = isset($known[is_scalar($row['id'] ?? null) ? (string) $row['id'] : '']) ? null : ImaginaWhatsDriver::inboundFrom($row, $account);
            if ($in === null || $in->at->greaterThan($now->subMinutes(self::FRESH_MINUTES)) || $in->at->lessThan($since)) {
                continue;
            }
            try {
                $count += (int) ($this->inbound->handle($account, $in, old: self::isOld($in->at)) !== null);
            } catch (Throwable $e) {
                report($e); // uno que falla no deja afuera a los demás (0.84.0); la próxima vuelta lo intenta otra vez
            }
        }
        // Sin cambiar `updated_at`: es una marca de la revisión, no un cambio de la cuenta.
        ChannelAccount::query()->whereKey($account->id)->toBase()->update(['inbound_synced_at' => $now]);
        if ($count > 0) {
            Log::info('igr.imagina_whats.recovered', ['account' => $account->id, 'messages' => $count]);
        }

        return $count;
    }

    /** Desde cuándo falta mirar: la primera vez, el último día sin pasar de cuando se conectó. */
    private static function from(ChannelAccount $account): CarbonImmutable
    {
        if ($account->inbound_synced_at !== null) {
            return CarbonImmutable::instance($account->inbound_synced_at);
        }
        $day = CarbonImmutable::now()->subDay();

        return $account->created_at !== null ? $day->max(CarbonImmutable::instance($account->created_at)->addMinutes(self::OVERLAP_MINUTES)) : $day;
    }

    private static function backKey(ChannelAccount $account): string
    {
        return RedisKey::for($account->workspace_id, 'iw:back:'.$account->id);
    }
}
