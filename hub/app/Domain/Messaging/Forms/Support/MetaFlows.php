<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Support;

use App\Domain\Messaging\Forms\Exceptions\ChatFormFailed;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * La API de formularios de Meta (WhatsApp Flows, 0.52.0) con el token del número (`Authorization: Bearer`, nunca en la URL
 * ni en el log). https://developers.facebook.com/documentation/business-messaging/whatsapp/flows/guides/flowsapi
 *
 * - `publish`: `POST /{WABA}/flows` con `name` (único en la WABA), `categories`, `flow_json` (texto) y `publish: true`, en
 *   una sola llamada. Si Meta lo crea pero no lo publica (errores de validación o requisitos de la cuenta), se borra el
 *   borrador y la falla dice por qué.
 * - `retire`: `POST /{FLOW-ID}/deprecate` del formulario que se reemplazó; una falla aquí no detiene nada.
 *
 * Publicar exige un negocio verificado y buena calidad de mensajes en Meta [verificar con una cuenta real].
 */
final class MetaFlows
{
    public const CATEGORIES = ['booking' => 'APPOINTMENT_BOOKING', 'quote' => 'LEAD_GENERATION', 'qualify' => 'LEAD_GENERATION'];

    /**
     * @param  array<string, mixed>  $json
     *
     * @throws ChatFormFailed
     */
    public function publish(ChannelAccount $account, string $name, string $kind, array $json): string
    {
        $waba = $account->credential('waba_id');
        $token = $account->credential('access_token');
        if ($waba === null || $token === null) {
            throw new ChatFormFailed(__('Falta la cuenta de WhatsApp Business o el token del número: vuelve a conectarlo.'), 'channel');
        }
        try {
            $response = Http::withToken($token)->timeout(30)->acceptJson()->post($this->url($waba.'/flows'), [
                'name' => $name,
                'categories' => [self::CATEGORIES[$kind] ?? 'OTHER'],
                'flow_json' => (string) json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'publish' => true,
            ]);
        } catch (ConnectionException) {
            throw new ChatFormFailed(__('No pudimos hablar con Meta. Intenta de nuevo en un momento.'), 'meta');
        }
        $id = is_scalar($response->json('id')) ? (string) $response->json('id') : null;
        if (! $response->successful() || $id === null) {
            throw new ChatFormFailed($this->error($response), 'meta');
        }
        $errors = array_values(array_filter((array) $response->json('validation_errors', []), 'is_array'));
        if ($errors !== [] || $response->json('success') === false) {
            $this->discard($token, $id);
            $first = is_string($errors[0]['message'] ?? null) ? $errors[0]['message'] : null;
            throw new ChatFormFailed(__('Meta no aceptó el formulario: :reason', ['reason' => $first ?? __('no dijo por qué')]), 'meta');
        }

        return $id;
    }

    public function retire(ChannelAccount $account, string $flowId): void
    {
        $token = $account->credential('access_token');
        if ($token === null) {
            return;
        }
        try {
            Http::withToken($token)->timeout(10)->acceptJson()->post($this->url($flowId.'/deprecate'));
        } catch (ConnectionException) {
            // Se queda publicado en Meta: no se vuelve a usar.
        }
    }

    /** Un borrador que no se publicó no sirve: se borra para no llenar la cuenta (solo se pueden borrar borradores). */
    private function discard(string $token, string $flowId): void
    {
        try {
            Http::withToken($token)->timeout(10)->acceptJson()->delete($this->url($flowId));
        } catch (ConnectionException) {
        }
    }

    private function error(Response $response): string
    {
        $message = $response->json('error.error_user_msg') ?? $response->json('error.message');

        return __('Meta no aceptó el formulario: :reason', ['reason' => is_string($message) && $message !== '' ? $message : __('respondió :status', ['status' => $response->status()])]);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/'.ltrim($path, '/');
    }
}
