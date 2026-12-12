<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Las llamadas de WhatsApp en la Cloud API de Meta (0.35.0, docs/diseno/llamadas-whatsapp.md §2), con el token del
 * número en `Authorization: Bearer …` (nunca en la URL ni en el registro):
 *
 * - **Acciones** `POST /{phone-number-id}/calls` con `{messaging_product: whatsapp, call_id, action}`: `pre_accept` y
 *   `accept` llevan la respuesta SDP del navegador (`session {sdp_type: answer, sdp}`, la misma en las dos); `reject` y
 *   `terminate` solo el ID. **`accept` lleva siempre `recording` y `transcription` en `DISABLED`** (`payload()` es la
 *   única forma de armar el cuerpo; una prueba lo amarra).
 * - **Llamar** (0.36.0) `POST /{phone-number-id}/calls` con `{messaging_product, to, action: connect, session {sdp_type:
 *   offer, sdp}}`: la oferta SDP es la del navegador de quien llama; Meta responde el ID (`calls[0].id`) y la respuesta
 *   SDP llega por el webhook (`connect` con `direction = BUSINESS_INITIATED`). **También lleva `recording` y
 *   `transcription` en `DISABLED`** (`connectPayload()`, amarrado por una prueba). Sin permiso vigente Meta responde
 *   el error 138006.
 * - **Ajustes** `GET|POST /{phone-number-id}/settings` con `calling` (`status`, `call_icon_visibility`, `call_hours`,
 *   `callback_permission_status`) y el buzón de voz apagado (`voicemail.status = DISABLED`: el buzón graba audio). La
 *   lectura trae `restrictions.restrictions_list` (Meta bloqueó las llamadas del número).
 *
 * Formas validadas contra la documentación de Meta del 11 de diciembre de 2026 (calling/reference y call-settings); los
 * campos marcados **[verificar]** se confirman con una app y un número reales.
 */
final class MetaCalling
{
    public const ACTIONS = ['pre_accept', 'accept', 'reject', 'terminate'];

    /** Apagado en todo lo que se manda a Meta: el hub no graba ni transcribe llamadas. */
    public const DISABLED = ['status' => 'DISABLED'];

    /**
     * El cuerpo de una acción. `accept` siempre con `recording` y `transcription` en `DISABLED`.
     *
     * @return array<string, mixed>
     */
    public static function payload(string $callId, string $action, ?string $sdp = null): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException('Acción de llamada desconocida');
        }
        $body = ['messaging_product' => 'whatsapp', 'call_id' => $callId, 'action' => $action];
        if (in_array($action, ['pre_accept', 'accept'], true)) {
            if ($sdp === null || trim($sdp) === '') {
                throw new \InvalidArgumentException('Falta la respuesta SDP');
            }
            $body['session'] = ['sdp_type' => 'answer', 'sdp' => self::sdp($sdp)];
        }
        if ($action === 'accept') {
            $body['recording'] = self::DISABLED;
            $body['transcription'] = self::DISABLED;
        }

        return $body;
    }

    /**
     * El cuerpo de una llamada del negocio (0.36.0): siempre con `recording` y `transcription` en `DISABLED`.
     *
     * @return array<string, mixed>
     */
    public static function connectPayload(string $to, string $sdp, ?string $tracking = null): array
    {
        $to = (string) preg_replace('/\D/', '', $to);
        if ($to === '') {
            throw new \InvalidArgumentException('Falta el número al que se llama');
        }
        if (trim($sdp) === '') {
            throw new \InvalidArgumentException('Falta la oferta SDP');
        }
        $body = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'action' => 'connect',
            'session' => ['sdp_type' => 'offer', 'sdp' => self::sdp($sdp)],
            'recording' => self::DISABLED,
            'transcription' => self::DISABLED,
        ];
        if ($tracking !== null && $tracking !== '') {
            $body['biz_opaque_callback_data'] = mb_substr($tracking, 0, 512);
        }

        return $body;
    }

    /**
     * Una descripción SDP con sus líneas en CRLF y el CRLF final (RFC 4566 §5): la petición JSON pasa por `TrimStrings`,
     * que le quita el último salto, y el navegador o Meta pueden rechazarla sin él.
     */
    public static function sdp(string $sdp): string
    {
        return (string) preg_replace("/\r?\n/", "\r\n", rtrim($sdp))."\r\n";
    }

    /** @throws CallingFailed */
    public function act(ChannelAccount $account, string $callId, string $action, ?string $sdp = null): void
    {
        $this->call(fn () => $this->http($account)->post($this->url($account, 'calls'), self::payload($callId, $action, $sdp)), __('Meta no aceptó la acción de la llamada'));
    }

    /**
     * Llama a una persona (0.36.0) y devuelve el ID de Meta de la llamada (`wacid.…`).
     *
     * @throws CallingFailed
     */
    public function connect(ChannelAccount $account, string $to, string $sdp, ?string $tracking = null): string
    {
        $response = $this->call(fn () => $this->http($account)->post($this->url($account, 'calls'), self::connectPayload($to, $sdp, $tracking)), __('Meta no hizo la llamada'));
        $id = $response->json('calls.0.id');
        if (! is_string($id) || $id === '') {
            throw new CallingFailed(__('Meta no devolvió el ID de la llamada.'));
        }

        return $id;
    }

    /**
     * Lo que Meta tiene guardado del número: `calling` y las restricciones.
     *
     * @return array{calling: array<string, mixed>, restrictions: list<array{type: string, reason: string|null, expiration: string|null}>}
     *
     * @throws CallingFailed
     */
    public function settings(ChannelAccount $account): array
    {
        $response = $this->call(fn () => $this->http($account)->get($this->url($account, 'settings')), __('Meta no entregó los ajustes de llamadas'));
        $calling = $response->json('calling');
        $restrictions = [];
        foreach ((array) $response->json('restrictions.restrictions_list', []) as $row) {
            if (is_array($row)) {
                $restrictions[] = [
                    'type' => is_scalar($row['type'] ?? null) ? (string) $row['type'] : 'unknown',
                    'reason' => is_scalar($row['reason'] ?? null) ? mb_substr((string) $row['reason'], 0, 300) : null,
                    'expiration' => is_scalar($row['expiration'] ?? null) ? (string) $row['expiration'] : null,
                ];
            }
        }

        return ['calling' => is_array($calling) ? $calling : [], 'restrictions' => $restrictions];
    }

    /**
     * Guarda los ajustes de llamadas del número. El buzón de voz va siempre apagado.
     *
     * @param  array<string, mixed>  $calling
     *
     * @throws CallingFailed
     */
    public function saveSettings(ChannelAccount $account, array $calling): void
    {
        $calling['voicemail'] = self::DISABLED;
        $this->call(fn () => $this->http($account)->post($this->url($account, 'settings'), ['calling' => $calling]), __('Meta no guardó los ajustes de llamadas'));
    }

    private function call(callable $request, string $what): Response
    {
        try {
            $response = $request();
        } catch (ConnectionException) {
            throw new CallingFailed(__(':what: Meta no respondió. Vuelve a intentarlo en un momento.', ['what' => $what]));
        }
        if (! $response->successful() || $response->json('success') === false) {
            $message = $response->json('error.error_user_msg') ?? $response->json('error.message');
            $details = $response->json('error.error_data.details');
            $detail = is_string($message) && $message !== '' ? $message : __('Meta respondió :status', ['status' => $response->status()]);
            $code = $response->json('error.code');
            throw new CallingFailed($what.': '.$detail.(is_string($details) && $details !== '' ? ' — '.$details : ''), is_scalar($code) ? (string) $code : null);
        }

        return $response;
    }

    private function http(ChannelAccount $account): PendingRequest
    {
        return Http::withToken((string) $account->credential('access_token'))->acceptJson()->timeout(10);
    }

    private function url(ChannelAccount $account, string $edge): string
    {
        return rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/'
            .$account->credential('phone_number_id').'/'.$edge;
    }
}
