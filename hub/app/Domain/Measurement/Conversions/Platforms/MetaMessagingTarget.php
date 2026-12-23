<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Conversions\Platforms;

use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\ConversionTarget;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Conversions API for Business Messaging de WhatsApp (0.69.9,
 * https://developers.facebook.com/docs/marketing-api/conversions-api/business-messaging). No usa el conjunto de datos
 * ni el token del destino de Meta (el del sitio web): el evento va al conjunto de datos de la cuenta de WhatsApp
 * Business del número que recibió el chat (`POST /{waba}/dataset` lo crea o devuelve el que ya tiene, y se guarda en
 * `channel_accounts.config.capi_dataset_id`) con el token de ese número, que necesita el permiso
 * `whatsapp_business_manage_events`. Solo números oficiales (`meta_cloud`): Imagina Whats y Zender no tienen cuenta de
 * WhatsApp Business ni anuncios de clic a WhatsApp.
 *
 * Qué se avisa, cuándo y con qué interruptor lo decide `AdChats\ChatConversions` (0.75.0); no depende de un destino
 * guardado. Se resuelve con `TargetRegistry::get()` y no está en `all()`, así no aparece como endpoint del destino ni lo usa el
 * enrutador de conversiones. Meta no quita los eventos repetidos de mensajería: un corte de la conexión después de
 * enviar no se reintenta.
 */
final class MetaMessagingTarget implements ConversionTarget
{
    public const KEY = 'meta_messaging';

    /** El permiso que pide Meta para el conjunto de datos y los eventos de WhatsApp. */
    public const SCOPE = 'whatsapp_business_manage_events';

    /** Dónde se guarda el conjunto de datos de la cuenta de WhatsApp Business en la configuración del número. */
    public const DATASET_KEY = 'capi_dataset_id';

    public function __construct(private readonly MetaCapiTarget $meta) {}

    /** Un número sirve si es el WhatsApp oficial de Meta, está activo y tiene su cuenta de WhatsApp Business. */
    public static function eligible(ChannelAccount $account): bool
    {
        return $account->provider === 'meta_cloud' && $account->isConnected() && $account->credential('waba_id') !== null;
    }

    /** ¿La conexión del número dice que no tiene el permiso? Sin conexión (token pegado a mano) no se sabe: se intenta. */
    public static function missingScope(ChannelAccount $account): bool
    {
        $connection = $account->linkedConnection();

        return $connection !== null && ! $connection->hasScope(self::SCOPE);
    }

    /**
     * Un corte antes de enviar (no se encontró el servidor, no conectó o falló el TLS) se reintenta. Uno esperando la
     * respuesta no: Meta pudo haber recibido el evento y no quita los repetidos de mensajería.
     */
    public static function connectionFailure(ConnectionException $e): DeliveryResult
    {
        $message = $e->getMessage();
        if (preg_match('/cURL error (6|7|35):/', $message) === 1 || preg_match('/(Connection|Resolving) timed out/i', $message) === 1) {
            return ErrorTranslator::connection('Meta', $message);
        }

        return new DeliveryResult(DeliveryResult::FAILED, 0, 'meta_messaging:ambiguous', (string) __('Se cortó la conexión esperando la respuesta de Meta y no sabemos si recibió el aviso del chat. No se reintenta para no contarlo dos veces: Meta no quita los repetidos de WhatsApp.'));
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function platform(): Platform
    {
        return Platform::Meta;
    }

    public function supports(AdDestination $destination, string $event): bool
    {
        return $destination->platform === Platform::Meta && isset(config('igr-measurement.events')[$event]['meta']);
    }

    public function build(ConversionInput $input, AdDestination $destination): array
    {
        throw new LogicException('Los eventos de mensajería se arman con MetaMessagingTarget::envelope().');
    }

    /**
     * El evento y el número por el que sale.
     *
     * @return array{channel_account_id: string, event: array<string, mixed>}
     */
    public function envelope(ChannelAccount $account, ConversionInput $input, string $eventName): array
    {
        return [
            'channel_account_id' => $account->id,
            'event' => $this->meta->buildBusinessMessaging($input, $eventName, (string) $account->credential('waba_id')),
        ];
    }

    public function matchKeys(array $payload): array
    {
        $event = is_array($payload['event'] ?? null) ? $payload['event'] : [];
        $keys = $this->meta->matchKeys($event);
        $user = is_array($event['user_data'] ?? null) ? $event['user_data'] : [];
        if (! empty($user['ctwa_clid'])) {
            $keys[] = 'click_id';
        }

        return $keys;
    }

    public function send(AdDestination $destination, array $payload): DeliveryResult
    {
        $event = $payload['event'] ?? null;
        $account = ChannelAccount::query()->where('workspace_id', $destination->workspace_id)
            ->whereKey((string) ($payload['channel_account_id'] ?? ''))->first();
        $token = $account?->credential('access_token');
        $waba = $account?->credential('waba_id');
        if (! is_array($event) || $account === null || ! self::eligible($account) || $token === null || $waba === null) {
            return new DeliveryResult(DeliveryResult::FAILED, 0, 'meta_messaging:no_account', (string) __('El número de WhatsApp oficial por el que llegó el chat ya no está conectado. Vuelve a conectarlo en Configuración → Conexiones → WhatsApp.'));
        }
        if (self::missingScope($account)) {
            return new DeliveryResult(DeliveryResult::FAILED, 0, 'meta_messaging:scope', ErrorTranslator::messagingPermission());
        }
        $dataset = $this->dataset($account, $token, $waba);
        if ($dataset instanceof DeliveryResult) {
            return $dataset;
        }
        try {
            $response = Http::timeout(15)->withToken($token)->asJson()
                ->post($this->graph().'/'.rawurlencode($dataset).'/events', ['data' => [$event]]);
        } catch (ConnectionException $e) {
            return self::connectionFailure($e);
        }
        if ($response->successful() && (int) $response->json('events_received', 0) >= 1) {
            return DeliveryResult::delivered($response->status());
        }
        if ((int) $response->json('error.code') === 100 && (int) $response->json('error.error_subcode') === 33) {
            // El conjunto de datos guardado ya no existe o no es accesible: se olvida y el reintento pide el vigente.
            $this->remember($account, null);

            return new DeliveryResult(DeliveryResult::RETRY, $response->status(), 'meta:100/33', (string) __('El conjunto de datos de WhatsApp ya no existe en Meta. Se pide otro y se reintenta.'));
        }

        return ErrorTranslator::metaMessaging($response);
    }

    public function test(AdDestination $destination): DeliveryResult
    {
        return new DeliveryResult(DeliveryResult::FAILED, 0, 'meta_messaging:test', (string) __('Los avisos de los chats de WhatsApp se prueban con una venta o un lead real del chat.'));
    }

    /** El conjunto de datos de la cuenta de WhatsApp Business: el guardado o el que da Meta (lo crea si no existe). */
    private function dataset(ChannelAccount $account, string $token, string $waba): string|DeliveryResult
    {
        $saved = $account->credential(self::DATASET_KEY);
        if ($saved !== null) {
            return $saved;
        }
        try {
            // Crear el conjunto de datos devuelve el que ya existe: repetirlo no crea otro.
            $response = Http::timeout(15)->withToken($token)->asForm()->post($this->graph().'/'.rawurlencode($waba).'/dataset');
        } catch (ConnectionException $e) {
            return ErrorTranslator::connection('Meta', $e->getMessage());
        }
        $id = $response->json('id') ?? $response->json('data.0.id');
        if (! $response->successful()) {
            return ErrorTranslator::metaMessaging($response);
        }
        if (! is_scalar($id) || preg_match('/^\d{5,30}$/', (string) $id) !== 1) {
            return new DeliveryResult(DeliveryResult::RETRY, $response->status(), 'meta_messaging:dataset', (string) __('Meta no devolvió el conjunto de datos de WhatsApp. Se reintentará.'));
        }
        $this->remember($account, (string) $id);

        return (string) $id;
    }

    /** Guarda u olvida el conjunto de datos leyendo el número otra vez, para no pisar otro cambio de su configuración. */
    private function remember(ChannelAccount $account, ?string $dataset): void
    {
        $fresh = ChannelAccount::query()->where('workspace_id', $account->workspace_id)->whereKey($account->id)->first();
        if ($fresh === null) {
            return;
        }
        $fresh->mergeConfig([self::DATASET_KEY => $dataset]);
        $fresh->saveQuietly();
        $account->mergeConfig([self::DATASET_KEY => $dataset]);
    }

    private function graph(): string
    {
        return rtrim((string) config('igr-measurement.meta.graph_url'), '/').'/'.config('igr-measurement.meta.graph_version');
    }
}
