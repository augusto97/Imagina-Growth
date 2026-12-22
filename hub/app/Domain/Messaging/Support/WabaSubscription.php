<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Los avisos (webhooks) de una cuenta de WhatsApp Business (WABA) llegan a las apps de Meta suscritas a ella:
 * `POST /{waba}/subscribed_apps` suscribe la app dueña del token y `GET /{waba}/subscribed_apps` dice cuáles lo están
 * (`data[].whatsapp_business_api_data {id, name}`). Los mensajes que escriben al número solo llegan a Imagina Growth si
 * la app de la plataforma (`igr-connections.meta.app_id`) está en esa lista. El token va siempre en el encabezado.
 * https://developers.facebook.com/docs/graph-api/reference/whats-app-business-account/subscribed_apps
 */
final class WabaSubscription
{
    /**
     * Suscribe la app del token y revisa si la de Imagina Growth quedó suscrita (`ours`: null si no se pudo saber).
     *
     * @return array{subscribed: bool, ours: bool|null, error: string|null}
     */
    public static function ensure(string $waba, string $token): array
    {
        try {
            $response = Http::withToken($token)->timeout(15)->acceptJson()->post(self::url($waba.'/subscribed_apps'));
        } catch (ConnectionException) {
            return ['subscribed' => false, 'ours' => null, 'error' => __('No pudimos comunicarnos con Meta.')];
        }
        if (! $response->successful()) {
            $message = $response->json('error.message');

            return ['subscribed' => false, 'ours' => null, 'error' => is_string($message) && $message !== '' ? mb_substr($message, 0, 200) : __('Meta respondió :status.', ['status' => $response->status()])];
        }
        $apps = self::apps($waba, $token);
        $ours = self::ourAppId();

        return ['subscribed' => true, 'ours' => $apps === null || $ours === null ? null : in_array($ours, array_column($apps, 'id'), true), 'error' => null];
    }

    /**
     * Lo que se le dice al dueño si lo que le escriban no va a llegar a la bandeja; null si quedó bien (0.77.0: lo usan
     * conectar a mano, «Comprobar conexión» y «Cambiar token», y solo entonces se quita el aviso de la tarjeta).
     *
     * @param  array{subscribed: bool, ours: bool|null, error: string|null}  $result
     */
    public static function problem(array $result): ?string
    {
        return match (true) {
            ! $result['subscribed'] => (string) __('El número quedó conectado para enviar, pero no pudimos suscribir la cuenta a los avisos de Meta (:msg): los mensajes que te escriban no llegarán a la bandeja. Revisa que el token tenga el permiso whatsapp_business_management y vuelve a conectar.', ['msg' => $result['error']]),
            $result['ours'] === false => (string) __('Ese token es de otra app de Meta: puedes enviar, pero los mensajes que te escriban llegan a esa app y no a la bandeja. Conecta el número con «Conectar WhatsApp con un clic» o crea el token con la app de Imagina Growth.'),
            default => null,
        };
    }

    /**
     * Las apps suscritas a la cuenta, o null si Meta no respondió.
     *
     * @return list<array{id: string, name: string|null}>|null
     */
    public static function apps(string $waba, string $token): ?array
    {
        if ($waba === '') {
            return null;
        }
        try {
            $response = Http::withToken($token)->timeout(15)->acceptJson()->get(self::url($waba.'/subscribed_apps'));
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        $out = [];
        foreach ((array) $response->json('data', []) as $row) {
            $app = is_array($row) && is_array($row['whatsapp_business_api_data'] ?? null) ? $row['whatsapp_business_api_data'] : $row;
            if (is_array($app) && is_scalar($app['id'] ?? null) && (string) $app['id'] !== '') {
                $out[] = ['id' => (string) $app['id'], 'name' => is_string($app['name'] ?? null) ? mb_substr($app['name'], 0, 120) : null];
            }
        }

        return $out;
    }

    /**
     * Las apps suscritas que no son la de Imagina Growth (null si no se pudo saber).
     *
     * @return list<array{id: string, name: string|null}>|null
     */
    public static function otherApps(string $waba, string $token): ?array
    {
        $apps = self::apps($waba, $token);
        if ($apps === null) {
            return null;
        }
        $ours = self::ourAppId();

        return array_values(array_filter($apps, fn (array $app) => $app['id'] !== $ours));
    }

    public static function ourAppId(): ?string
    {
        $id = trim((string) config('igr-connections.meta.app_id'));

        return $id !== '' ? $id : null;
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/'.ltrim($path, '/');
    }
}
