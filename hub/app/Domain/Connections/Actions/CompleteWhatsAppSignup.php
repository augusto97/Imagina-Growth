<?php

declare(strict_types=1);

namespace App\Domain\Connections\Actions;

use App\Domain\Connections\Data\TokenSet;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\MetaProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WabaSubscription;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * WhatsApp con un clic (Embedded Signup v5). La ventana de Meta devuelve el código (vive 5 minutos) y, por
 * `postMessage`, el evento `FINISH` (número nuevo en la Cloud API) o `FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING`
 * (coexistencia: el número sigue en la app de WhatsApp Business) con la cuenta, `phone_number_id` y `business_id`.
 * La cuenta llega en `waba_id` (v4) o en `messaging_account_ids` (v5); la SPA manda la primera en `waba_id` y todas en
 * `waba_ids`. https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/version-5
 *
 * 1. Canjea el código por el token del negocio y lo revisa con `debug_token`: que sea de esta app, que tenga
 *    `whatsapp_business_management` y `whatsapp_business_messaging`, y que la WABA esté entre las autorizadas.
 *    Si la ventana no dijo la cuenta (su mensaje no llegó o cambió de forma; 0.69.2), se toma de los permisos del
 *    token (`granular_scopes` de `whatsapp_business_management`); con varias, la que tiene el número elegido.
 * 2. Guarda la conexión (`meta_whatsapp`, sujeto `waba:{id}`) con el token cifrado.
 * 3. Suscribe la app a los webhooks de la WABA (`POST /{waba}/subscribed_apps`).
 * 4. Deja listo con AttachWhatsAppNumber el número que eligió la persona en la ventana (o el único de la cuenta).
 *    No lo conecta solo si ya funciona en la API y la cuenta tiene otra app de Meta (`held`, 0.69.2): ahí devuelve la
 *    lista de números para que la persona elija, así un número de otra app no empieza a recibir respuestas de aquí
 *    sin que lo pida. Sin número elegido y con varios, también devuelve la lista.
 */
final class CompleteWhatsAppSignup
{
    public const COEXISTENCE_EVENT = 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING';

    private const SCOPES = ['whatsapp_business_management', 'whatsapp_business_messaging'];

    /** Cuántas cuentas se revisan como mucho para encontrar el número elegido. */
    private const MAX_WABAS = 10;

    public function __construct(
        private readonly CompleteAuthorization $authorization,
        private readonly AttachWhatsAppNumber $attach,
        private readonly RecordAuditLog $audit,
        private readonly MetaProvider $meta = new MetaProvider(ConnectionProvider::MetaWhatsApp),
    ) {}

    /**
     * @param  array{code: string, event?: string|null, waba_id?: string|null, waba_ids?: list<string>|null, phone_number_id?: string|null, business_id?: string|null, is_on_biz_app?: bool|null, window_event?: string|null, window_keys?: list<string>|null}  $input
     * @return array{connection: OAuthConnection, account: ChannelAccount|null, phones: list<array<string, mixed>>}
     *
     * @throws ConnectionError
     */
    public function handle(string $workspaceId, string $userId, array $input): array
    {
        $tokens = $this->meta->exchange($input['code'], null);
        $missing = array_values(array_diff(self::SCOPES, $tokens->scopes));
        if ($missing !== []) {
            // 0.81.0: se nombra el permiso que falta, como lo llama Meta.
            throw new ConnectionError(__('Meta no dio este permiso de WhatsApp: :permisos. Conecta otra vez, elige tu portafolio y tu cuenta de WhatsApp Business y llega hasta la última pantalla sin quitar permisos.', ['permisos' => implode(', ', $missing)]), 'scopes');
        }
        $granted = (array) ($tokens->assets['granted'] ?? []);
        $wabas = $granted['whatsapp_business_management'] ?? null;
        $chosen = isset($input['phone_number_id']) && $input['phone_number_id'] !== '' ? (string) $input['phone_number_id'] : null;
        [$waba, $phones, $from] = $this->account(self::candidates($input), is_array($wabas) ? array_values(array_map('strval', $wabas)) : null, $chosen, $tokens->accessToken);

        // El `business_id` lo manda el navegador (0.67.0, auditoría C14): se guarda solo si el token lo autorizó
        // (`business_management` con ese ID, o sin lista = todos). La conexión se identifica con el usuario del token
        // (`debug_token`), igual que las demás conexiones de Meta: es lo que busca el borrado de datos de Meta.
        $businessId = isset($input['business_id']) && $input['business_id'] !== '' ? (string) $input['business_id'] : null;
        if ($businessId !== null && ! (array_key_exists('business_management', $granted)
            && ($granted['business_management'] === null || in_array($businessId, (array) $granted['business_management'], true)))) {
            $businessId = null;
        }

        $coexistence = ($input['event'] ?? null) === self::COEXISTENCE_EVENT || ($input['is_on_biz_app'] ?? false) === true;
        $subscribed = $this->meta->send('post', $waba.'/subscribed_apps', $tokens->accessToken)->successful();
        $connection = $this->authorization->save($workspaceId, $userId, ConnectionProvider::MetaWhatsApp, 'waba:'.$waba, new TokenSet(
            accessToken: $tokens->accessToken,
            expiresAt: $tokens->expiresAt,
            scopes: $tokens->scopes,
            externalId: $tokens->externalId,
            accountName: $tokens->accountName,
            assets: $tokens->assets + ['whatsapp' => ['waba_id' => $waba, 'business_id' => $businessId, 'coexistence' => $coexistence, 'subscribed' => $subscribed]],
        ));
        $phones ??= $this->attach->phones($waba, $tokens->accessToken);
        $row = null;
        foreach ($phones as $phone) {
            if ($phone['id'] === $chosen) {
                $row = $phone;
            }
        }
        if ($row === null && count($phones) === 1) {
            $row = $phones[0];
        }
        $held = $row !== null && $this->held($row, $coexistence, $workspaceId, $waba, $tokens->accessToken);
        $this->audit->handle('connection.connected', $connection, array_filter([
            'provider' => 'meta_whatsapp',
            'coexistence' => $coexistence,
            'subscribed' => $subscribed,
            'waba_from' => $from,
            'held' => $held ?: null,
            'window_event' => $input['window_event'] ?? null,
            'window_keys' => $from === 'token' && ($input['window_keys'] ?? []) !== [] ? implode(',', (array) $input['window_keys']) : null,
        ], fn ($v) => $v !== null), $workspaceId, null, $userId);

        if ($row === null || $held) {
            if ($phones === []) {
                throw new ConnectionError(__('La cuenta de WhatsApp no tiene números. Agrega uno en el Administrador de WhatsApp y vuelve a conectar.'), 'asset');
            }

            return ['connection' => $connection, 'account' => null, 'phones' => $phones];
        }

        return ['connection' => $connection, 'account' => $this->attach->handle($connection, $row['id']), 'phones' => $phones];
    }

    /**
     * Las cuentas que dijo la ventana (`waba_id` y `waba_ids`), sin repetir.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    private static function candidates(array $input): array
    {
        $ids = array_merge([$input['waba_id'] ?? null], (array) ($input['waba_ids'] ?? []));

        return array_values(array_unique(array_filter(array_map(fn ($id) => is_scalar($id) ? (string) $id : '', $ids), fn (string $id) => $id !== '')));
    }

    /**
     * La cuenta de WhatsApp a conectar: la que dijo la ventana (si el token la autorizó) o, si no dijo ninguna, las del
     * token. Con varias, la que tiene el número elegido (sus números quedan leídos); si ninguna lo tiene, la primera.
     *
     * @param  list<string>  $candidates
     * @param  list<string>|null  $granted  null = el token no limita las cuentas
     * @return array{0: string, 1: list<array{id: string, display_phone_number: string|null, verified_name: string|null, quality_rating: string|null, is_on_biz_app: bool, on_api: bool}>|null, 2: string}
     *
     * @throws ConnectionError
     */
    private function account(array $candidates, ?array $granted, ?string $chosen, string $token): array
    {
        $from = 'window';
        if ($candidates === []) {
            $candidates = $granted ?? [];
            $from = 'token';
        } elseif ($granted !== null) {
            $candidates = array_values(array_intersect($candidates, $granted));
            if ($candidates === []) {
                throw new ConnectionError(__('Esa cuenta de WhatsApp no está entre las que autorizaste en Meta. Conecta otra vez y elígela en la ventana de Meta.'), 'asset');
            }
        }
        if ($candidates === []) {
            throw new ConnectionError(__('Meta no dijo qué cuenta de WhatsApp compartiste. Vuelve a intentarlo y, en la última pantalla de la ventana, pulsa «Finalizar».'), 'asset');
        }
        if (count($candidates) === 1 || $chosen === null) {
            return [$candidates[0], null, $from];
        }
        foreach (array_slice($candidates, 0, self::MAX_WABAS) as $waba) {
            $phones = $this->attach->phones($waba, $token);
            foreach ($phones as $phone) {
                if ($phone['id'] === $chosen) {
                    return [$waba, $phones, $from];
                }
            }
        }

        return [$candidates[0], null, $from];
    }

    /**
     * Si el número elegido se deja para que la persona lo confirme en la lista: ya funciona en la API, no es de la app
     * de WhatsApp Business, no está conectado ya en este espacio de trabajo (reconectar sí lo conecta) y la cuenta tiene
     * otra app de Meta suscrita (o Meta no dijo cuáles).
     *
     * @param  array{id: string, is_on_biz_app: bool, on_api: bool}  $row
     */
    private function held(array $row, bool $coexistence, string $workspaceId, string $waba, string $token): bool
    {
        if (! $row['on_api'] || $row['is_on_biz_app'] || $coexistence) {
            return false;
        }
        $here = ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('provider', 'meta_cloud')
            ->where('external_id', $row['id'])->where('status', '!=', 'disconnected')->exists();
        if ($here) {
            return false;
        }

        return WabaSubscription::otherApps($waba, $token) !== [];
    }
}
