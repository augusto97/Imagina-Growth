<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * **La** suscripción de la app a una página de Facebook (0.69.4). `POST /{página}/subscribed_apps` **reemplaza** la
 * lista completa de campos: lo que no se manda se borra. Por eso todo flujo (conectar Messenger o Instagram, volver a
 * conectar, «Comentarios», «Comentarios al chat», la IA de los comentarios y conectar la página en Leads de anuncios)
 * pasa por aquí y manda siempre `FIELDS` unida a lo que la página ya tenía para esta app (`GET /{página}/subscribed_apps`).
 *
 * Si Meta rechaza la lista (un token sin `pages_messaging`, por ejemplo), se intenta otra vez sin los de la ruta de la
 * conversación, después sin los ecos, después con lo de antes más `feed` y `leadgen`, y luego solo con `leadgen`: nunca se
 * borra lo que ya estaba. El token va en el encabezado.
 * https://developers.facebook.com/docs/graph-api/reference/page/subscribed_apps
 */
final class MetaPageSubscription
{
    /** Messenger (`MetaMessengerDriver`). Necesitan `pages_messaging`. */
    public const MESSAGING_FIELDS = ['messages', 'messaging_postbacks', 'message_deliveries', 'message_reads', 'messaging_referrals', 'message_reactions'];

    /**
     * La ruta de la conversación (0.69.9): `standby` trae los mensajes de un chat que controla otra app (la bandeja de Meta
     * o su agente de IA) y `messaging_handovers` los traspasos. Meta pide suscribir los dos («Subscribe all apps to the
     * following webhooks topics», Conversation Routing). Si no quedan, Messenger igual funciona.
     */
    public const ROUTING_FIELDS = ['standby', 'messaging_handovers'];

    /**
     * Lo que la página envía (0.77.0): lo que el equipo responde desde Messenger o Meta Business Suite entra al chat y pausa a
     * la IA. En una página es un campo aparte; en Instagram llega dentro de `messages`. Pide lo mismo que los mensajes
     * (`pages_messaging` y `pages_manage_metadata`). Si no queda, Messenger igual funciona.
     * https://developers.facebook.com/documentation/business-messaging/messenger-platform/webhooks/webhook-events/message-echoes
     */
    public const ECHO_FIELDS = ['message_echoes'];

    /** Comentarios de la página (`MetaCommentWebhook`) y clientes potenciales de Meta Lead Ads (`MetaLeadgenWebhook`). */
    public const BASE_FIELDS = ['feed', 'leadgen'];

    /** Todo lo que usa Imagina Growth de una página: lo que se suscribe y lo que dice la guía de la app (`SetupGuideValues`). */
    public const FIELDS = [...self::MESSAGING_FIELDS, ...self::ECHO_FIELDS, ...self::ROUTING_FIELDS, ...self::BASE_FIELDS];

    /** Lo que se pide en cada intento, de más a menos. */
    private const ATTEMPTS = [self::FIELDS, [...self::MESSAGING_FIELDS, ...self::ECHO_FIELDS, ...self::BASE_FIELDS], [...self::MESSAGING_FIELDS, ...self::BASE_FIELDS], self::BASE_FIELDS, ['leadgen']];

    /**
     * Suscribe la página a `FIELDS` sin quitarle los campos que ya tenía. `fields` es con lo que quedó la página (o lo
     * que tenía, si no se pudo), `missing` los de `FIELDS` que no quedaron y `error` el primer motivo de Meta, aunque un
     * intento con menos campos haya salido bien.
     *
     * @return array{ok: bool, fields: list<string>, missing: list<string>, error: string|null}
     */
    public static function ensure(string $pageId, string $token): array
    {
        $current = self::current($pageId, $token) ?? [];
        $error = null;
        foreach (self::ATTEMPTS as $wanted) {
            $fields = array_values(array_unique([...$current, ...$wanted]));
            try {
                $response = Http::withToken($token)->timeout(15)->acceptJson()->post(self::url($pageId.'/subscribed_apps'), [
                    'subscribed_fields' => implode(',', $fields),
                ]);
            } catch (ConnectionException) {
                return self::result(false, $current, $error ?? __('No pudimos comunicarnos con Meta.'));
            }
            if ($response->successful()) {
                return self::result(true, $fields, $error);
            }
            $error ??= self::errorMessage($response);
            if (! self::fewerMayWork($response)) {
                break;
            }
        }

        return self::result(false, $current, $error);
    }

    /**
     * Los campos de la página a los que ya está suscrita la app de Imagina Growth, o null si no se pudo saber (sin el ID
     * de la app en Plataforma → Ajustes o si Meta no respondió).
     *
     * @return list<string>|null
     */
    public static function current(string $pageId, string $token): ?array
    {
        $appId = WabaSubscription::ourAppId();
        if ($appId === null) {
            return null;
        }
        try {
            $response = Http::withToken($token)->timeout(15)->acceptJson()->get(self::url($pageId.'/subscribed_apps'));
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        foreach ((array) $response->json('data', []) as $app) {
            if (is_array($app) && (string) ($app['id'] ?? '') === $appId) {
                return array_values(array_unique(array_filter(array_map(
                    fn ($f) => is_array($f) ? (string) ($f['name'] ?? '') : (is_scalar($f) ? (string) $f : ''),
                    (array) ($app['subscribed_fields'] ?? []),
                ))));
            }
        }

        return []; // la app todavía no está suscrita a la página
    }

    /**
     * @param  list<string>  $fields
     * @return array{ok: bool, fields: list<string>, missing: list<string>, error: string|null}
     */
    private static function result(bool $ok, array $fields, ?string $error): array
    {
        return ['ok' => $ok, 'fields' => $fields, 'missing' => array_values(array_diff(self::FIELDS, $fields)), 'error' => $error];
    }

    /** Un token vencido (190), un límite de Meta (4, 17, 32, 613) o un error del servidor no cambian con menos campos. */
    private static function fewerMayWork(Response $response): bool
    {
        $code = (int) $response->json('error.code');

        return $response->status() < 500 && ! in_array($code, [4, 17, 32, 190, 613], true);
    }

    private static function errorMessage(Response $response): string
    {
        $message = $response->json('error.message');

        return is_string($message) && $message !== '' ? mb_substr($message, 0, 300) : __('Meta respondió :status.', ['status' => $response->status()]);
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/'.ltrim($path, '/');
    }
}
