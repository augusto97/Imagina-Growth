<?php

declare(strict_types=1);

namespace App\Domain\Agency\Alerts;

use Illuminate\Support\Facades\DB;

/**
 * «Clientes de tu agencia» de «Mis avisos» (0.87.0): por dónde quiere cada persona de la agencia saber que a un cliente se le cayó algo o que ya volvió.
 * Es de la persona en su agencia (`account_user.notices`) y no de un negocio: vale para todos los clientes y se elige desde cualquiera.
 * De fábrica, por todos.
 */
final class AgencyNotices
{
    public const GROUP = 'agency';

    /** La campana, el correo de la plataforma y el celular o el navegador. */
    public const CHANNELS = ['in_app', 'email', 'push'];

    /** @return array<string, bool> */
    public static function read(mixed $saved): array
    {
        $saved = is_string($saved) ? json_decode($saved, true) : $saved;
        $out = [];
        foreach (self::CHANNELS as $channel) {
            $out[$channel] = ! is_array($saved) || ($saved[$channel] ?? true) === true;
        }

        return $out;
    }

    /** @return array<string, bool> */
    public static function for(string $accountId, string $userId): array
    {
        return self::read(DB::table('account_user')->where('account_id', $accountId)->where('user_id', $userId)->value('notices'));
    }

    /** @param  array<mixed>  $given  solo cambia los canales que vengan */
    public static function save(string $accountId, string $userId, array $given): void
    {
        $settings = self::for($accountId, $userId);
        foreach (self::CHANNELS as $channel) {
            if (array_key_exists($channel, $given)) {
                $settings[$channel] = (bool) $given[$channel];
            }
        }
        self::put($accountId, $userId, $settings);
    }

    /** @return array<string, mixed> todo lo que guardó: estos canales y lo de `ChargeNotices` (0.94.0) */
    public static function raw(string $accountId, string $userId): array
    {
        $saved = DB::table('account_user')->where('account_id', $accountId)->where('user_id', $userId)->value('notices');
        $saved = is_string($saved) ? json_decode($saved, true) : $saved;

        return is_array($saved) ? $saved : [];
    }

    /** @param  array<string, mixed>  $settings  lo que cambia; lo demás queda igual */
    public static function put(string $accountId, string $userId, array $settings): void
    {
        // Sin tocar `updated_at`: dice cuándo la invitaron o le cambiaron el rol (`AgencyPeople`), y elegir sus avisos no es eso.
        DB::table('account_user')->where('account_id', $accountId)->where('user_id', $userId)->update(['notices' => json_encode($settings + self::raw($accountId, $userId))]);
    }
}
