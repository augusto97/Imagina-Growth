<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * La calidad y el límite de mensajes de un número oficial de WhatsApp (0.69.9). Desde 2026 el aviso
 * `phone_number_quality_update` solo trae el límite (`max_daily_conversations_per_business`) y ya no el color de la
 * calidad, así que `refresh()` lo pregunta a Meta (`quality_rating` y `whatsapp_business_manager_messaging_limit`) cada
 * hora con `igr:whatsapp:numbers`. `SendPolicy` frena el marketing con la calidad en rojo y el detector de hallazgos
 * avisa al dueño.
 */
final class WhatsAppNumberHealth
{
    /** Guarda lo que cambió y deja en el log el paso a rojo (una vez, no en cada consulta). */
    public static function apply(ChannelAccount $account, ?string $quality, ?string $tier): void
    {
        $quality = $quality !== null && trim($quality) !== '' ? strtoupper(trim($quality)) : null;
        $wasRed = strtoupper((string) $account->quality_rating) === 'RED';
        $account->forceFill(array_filter(['quality_rating' => $quality, 'messaging_limit_tier' => $tier], fn ($v) => $v !== null))->save();
        if ($quality === 'RED' && ! $wasRed) {
            Log::warning('igr.messaging.quality_red', ['account' => $account->id]);
        }
    }

    /** Pregunta a Meta y guarda; false si Meta no respondió (el número sigue como estaba). */
    public static function refresh(ChannelAccount $account, MetaCloudDriver $meta): bool
    {
        try {
            $info = $meta->phoneInfo($account);
        } catch (ConnectionException|RuntimeException) {
            return false;
        }
        self::apply($account, $info['quality_rating'], $info['messaging_limit_tier']);
        if ($account->problem !== null) {
            self::recheck($account, $meta);
        }

        return true;
    }

    /**
     * Un número con problemas que ya respondió a Meta (0.77.0): la clave, el permiso o el registro ya sirven; si era el pago o
     * una sanción, se le pregunta si puede enviar. Devuelve si quedó bien.
     */
    public static function recheck(ChannelAccount $account, MetaCloudDriver $meta): bool
    {
        if (in_array($account->problem, ChannelFault::LATE, true) && $meta->canSend($account) !== 'AVAILABLE') {
            return false;
        }
        if (in_array($account->problem, [ChannelFault::NUMBER, ChannelFault::PERMISSION], true) && ($meta->liveOnApi($account) !== true || $meta->canSend($account) === 'BLOCKED')) {
            return false; // leer el número no prueba que pueda enviar
        }
        app(ChannelHealth::class)->recovered($account);

        return true;
    }
}
