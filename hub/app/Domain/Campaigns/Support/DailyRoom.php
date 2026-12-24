<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Support;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Calls\Support\CallingRequirements;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SendCaps;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A cuántas personas por día le puede escribir una campaña, en un solo lugar (0.93.0): lo usan la revisión, el envío y la cuenta de cuándo
 * termina (`Pace\PaceForecast`), para que las tres digan lo mismo.
 *
 * - WhatsApp: lo que eligió la persona (`daily_cap`, 0.78.0) o, si va por tandas, el 90 % de las personas nuevas al día que Meta le deja a
 *   ese número. El resto queda para los avisos automáticos, que gastan el mismo límite. Son 24 horas corridas, no el día del calendario.
 * - Correo por tandas desde un dominio nuevo: lo que falta del tope de hoy (`SendCaps`); lo que pase de ahí Amazon no lo dejaría salir.
 *
 * Una campaña sin tandas sigue como siempre: solo la frena `daily_cap`, si la persona lo eligió.
 */
final class DailyRoom
{
    /** La parte del límite de Meta que usa una campaña. */
    public const SHARE = 0.9;

    /** Las personas nuevas al día que Meta le deja a este número (`PHP_INT_MAX` sin límite), o null si no se sabe o no es WhatsApp oficial. */
    public static function ofNumber(?ChannelAccount $account): ?int
    {
        $limit = $account?->provider === 'meta_cloud' ? CallingRequirements::limitOf($account->messaging_limit_tier) : null;

        return $limit === null || $limit <= 0 ? null : $limit;
    }

    public static function share(int $limit): int
    {
        return max(1, (int) floor($limit * self::SHARE));
    }

    /** La cuenta que envía: el número elegido en la campaña o la de siempre del canal. */
    public static function account(Campaign $campaign): ?ChannelAccount
    {
        return $campaign->channel_account_id !== null
            ? ChannelAccount::query()->find($campaign->channel_account_id)
            : ChannelAccount::defaultFor(Channel::from($campaign->channel));
    }

    /** A cuántas en 24 horas corridas, o null sin tope. */
    public static function perDay(Campaign $campaign, ?ChannelAccount $account): ?int
    {
        if ($campaign->daily_cap !== null || $campaign->pace === null) {
            return $campaign->daily_cap;
        }
        $limit = $campaign->channel === Channel::WhatsApp->value ? self::ofNumber($account) : null;

        return $limit === null || $limit === PHP_INT_MAX ? null : self::share($limit);
    }

    /** Cuántas personas más puede recibir ahora mismo, o null sin tope. */
    public static function left(Campaign $campaign, CarbonImmutable $now): ?int
    {
        if ($campaign->daily_cap === null && $campaign->pace === null) {
            return null;
        }
        $account = self::account($campaign);
        $cap = self::perDay($campaign, $account);
        $left = $cap === null ? null
            : max(0, $cap - Message::query()->where('campaign_id', $campaign->id)->where('created_at', '>', $now->subDay())->count());
        $warmup = $campaign->pace === null ? null : self::warmupLeft($campaign, $account);

        return $left === null || $warmup === null ? $left ?? $warmup : min($left, $warmup);
    }

    /** Lo que falta del tope de hoy de un dominio de correo nuevo, sin lo que ya espera en la fila; null si no tiene tope. */
    public static function warmupLeft(Campaign $campaign, ?ChannelAccount $account): ?int
    {
        $warmup = $account === null || $campaign->channel !== Channel::Email->value ? null : SendCaps::warmup($account);
        if ($account === null || $warmup === null || $warmup['limit'] === null) {
            return null;
        }
        $ahead = DB::table('messages')->where('workspace_id', $account->workspace_id)->where('channel_account_id', $account->id)->whereIn('status', ['queued', 'deferred'])->count();

        return max(0, $warmup['limit'] - $warmup['sent_today'] - $ahead);
    }

    /**
     * El tope de cada día desde hoy (UTC, como lo cuenta `SendCaps`) de un dominio de correo nuevo: null sin tope; un día que no está en la
     * lista ya no lo tiene.
     *
     * @return array<string, int>|null fecha → cuántos correos más pueden salir ese día
     */
    public static function warmupDays(Campaign $campaign, ?ChannelAccount $account, CarbonImmutable $now): ?array
    {
        $today = self::warmupLeft($campaign, $account);
        $warmup = $account === null || $today === null ? null : SendCaps::warmup($account);
        if ($today === null || $warmup === null) {
            return null;
        }
        $schedule = array_values(array_map(intval(...), (array) config('igr-messaging.warmup')));
        $days = [$now->utc()->toDateString() => $today];
        foreach (array_slice($schedule, $warmup['day']) as $i => $limit) {
            $days[$now->utc()->addDays($i + 1)->toDateString()] = $limit;
        }

        return $days;
    }
}
