<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Actions\CreateChannelAccount;
use App\Domain\Messaging\Actions\RotateWebhookUrlToken;
use App\Domain\Messaging\Channels\Drivers\BulkGateSmsDriver;
use App\Domain\Messaging\Channels\Drivers\InfobipSmsDriver;
use App\Domain\Messaging\Channels\Sms\BulkGateApi;
use App\Domain\Messaging\Channels\Sms\InfobipApi;
use App\Domain\Messaging\Channels\Sms\SmsSender;
use App\Domain\Messaging\Channels\Sms\SmsSetupFailed;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Messaging\Support\WebhookUrlToken;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Conexiones → SMS con la cuenta propia del cliente en Infobip o BulkGate (0.58.0, modulos.md M07). Se prueba la
 * clave antes de guardar (sin enviar nada) y la respuesta trae la URL del aviso (webhook) que el cliente pega a mano en
 * el panel del proveedor: en Infobip, para las respuestas y las bajas (los reportes de entrega se piden en cada envío);
 * en BulkGate, para los reportes y las respuestas. Los secretos van cifrados en `config` y nunca vuelven.
 */
final class SmsChannelController
{
    /** Proveedores de SMS de esta pantalla con la URL del aviso con token. */
    public const PROVIDERS = [InfobipSmsDriver::PROVIDER, BulkGateSmsDriver::PROVIDER];

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly RecordAuditLog $audit,
        private readonly CreateChannelAccount $create,
    ) {}

    /** POST /api/w/{ws}/channels/sms/infobip {base_url, api_key, from, display_name?} */
    public function infobip(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'base_url' => ['required', 'string', 'max:300'],
            'api_key' => ['required', 'string', 'min:20', 'max:300', 'regex:/^\S+$/'],
            'from' => ['required', 'string', 'max:30'],
            'display_name' => ['nullable', 'string', 'max:120'],
        ], [], ['base_url' => __('URL base'), 'api_key' => __('clave de API'), 'from' => __('remitente')]);
        $baseUrl = InfobipApi::normalizeBaseUrl($data['base_url'])
            ?? throw ValidationException::withMessages(['base_url' => __('Escribe la URL base de tu cuenta de Infobip, como xxxxx.api.infobip.com o, fuera de Europa, xxxxx.api-us.infobip.com (sin ruta).')]);
        $sender = SmsSender::parse($data['from'], $this->country())
            ?? throw ValidationException::withMessages(['from' => __('Escribe un número válido, un código corto o un nombre de 3 a 11 letras y números (sin espacios).')]);
        $balance = $this->checked(fn () => InfobipApi::check($baseUrl, $data['api_key']));
        $account = $this->create->handle($this->current->id(), Channel::Sms, InfobipSmsDriver::PROVIDER, $data['display_name'] ?? __('SMS (Infobip)'), [
            'base_url' => $baseUrl, 'api_key' => $data['api_key'], 'from' => $sender['value'], 'balance' => self::balanceConfig($balance),
            WebhookUrlToken::CONFIG_KEY => Str::random(WebhookUrlToken::LENGTH),
        ], $sender['value'], $sender['value'], 'active');
        $this->audit->handle('channel.created', $account, ['provider' => InfobipSmsDriver::PROVIDER], $account->workspace_id);

        return $this->created($account);
    }

    /** POST /api/w/{ws}/channels/sms/bulkgate {application_id, application_token, sender_id, sender_value?, display_name?} */
    public function bulkgate(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'application_id' => ['required', 'regex:/^\d{1,12}$/'],
            'application_token' => ['required', 'string', 'min:20', 'max:200', 'regex:/^\S+$/'],
            'sender_id' => ['required', 'string', Rule::in(BulkGateApi::SENDER_TYPES)],
            'sender_value' => ['nullable', 'string', 'max:30'],
            'display_name' => ['nullable', 'string', 'max:120'],
        ], [], ['application_id' => __('ID de la aplicación'), 'application_token' => __('token de la aplicación'), 'sender_id' => __('tipo de remitente'), 'sender_value' => __('remitente')]);
        $applicationId = (string) $data['application_id'];
        $senderValue = $this->bulkGateSender((string) $data['sender_id'], isset($data['sender_value']) ? (string) $data['sender_value'] : null);
        $balance = $this->checked(fn () => BulkGateApi::check($applicationId, $data['application_token']));
        $account = $this->create->handle($this->current->id(), Channel::Sms, BulkGateSmsDriver::PROVIDER, $data['display_name'] ?? __('SMS (BulkGate)'), array_filter([
            'application_id' => $applicationId, 'application_token' => $data['application_token'], 'sender_id' => $data['sender_id'],
            'sender_value' => $senderValue, 'balance' => self::balanceConfig($balance),
            WebhookUrlToken::CONFIG_KEY => Str::random(WebhookUrlToken::LENGTH),
        ], fn ($v) => $v !== null), $applicationId, $senderValue, 'active');
        $this->audit->handle('channel.created', $account, ['provider' => BulkGateSmsDriver::PROVIDER], $account->workspace_id);

        return $this->created($account);
    }

    /**
     * «Comprobar conexión» (`POST channels/{id}/sync`): vuelve a probar la clave y lee el saldo. Si falla, queda el
     * motivo en `last_error` y responde 422 con él.
     */
    public static function check(ChannelAccount $account): ChannelAccount
    {
        try {
            $balance = match ($account->provider) {
                InfobipSmsDriver::PROVIDER => InfobipApi::check((string) $account->credential('base_url'), (string) $account->credential('api_key')),
                default => BulkGateApi::check((string) $account->credential('application_id'), (string) $account->credential('application_token')),
            };
        } catch (SmsSetupFailed $e) {
            $account->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
            throw ValidationException::withMessages(['account' => $e->getMessage()]);
        }
        $account->mergeConfig(['balance' => self::balanceConfig($balance)]);
        $account->forceFill(['last_error' => null])->save();
        app(ChannelHealth::class)->retry($account); // la clave sirve (0.77.0)

        return $account;
    }

    /**
     * El valor del remitente según su tipo: `gText` un nombre de 3 a 11 caracteres (letras, números, espacio, punto o
     * guion, como los ejemplos de BulkGate **[verificar]**), `gOwn` un número verificado allá (E.164), `gProfile` el
     * número del perfil; `gSystem` y `gShort` no llevan valor.
     */
    private function bulkGateSender(string $type, ?string $value): ?string
    {
        $value = $value !== null ? trim($value) : null;
        if (! in_array($type, BulkGateApi::SENDER_TYPES_WITH_VALUE, true)) {
            return null;
        }
        $valid = match ($type) {
            'gText' => $value !== null && preg_match('/^[A-Za-z0-9 .\-]{'.SmsSender::ALPHA_MIN.','.SmsSender::ALPHA_MAX.'}$/', $value) === 1 && preg_match('/[A-Za-z]/', $value) === 1 ? $value : null,
            'gOwn' => $value !== null ? SmsSender::phone($value, $this->country()) : null,
            default => $value !== null && preg_match('/^\d{1,12}$/', $value) === 1 ? $value : null,
        };
        if ($valid === null) {
            throw ValidationException::withMessages(['sender_value' => match ($type) {
                'gText' => __('Escribe el nombre del remitente: de 3 a 11 caracteres entre letras, números, espacios, puntos o guiones.'),
                'gOwn' => __('Escribe tu número verificado en BulkGate, con el indicativo del país.'),
                default => __('Escribe el número del perfil de remitentes de BulkGate.'),
            }]);
        }

        return $valid;
    }

    /**
     * POST /api/w/{ws}/channels/{channel}/webhook-token (0.67.0, auditoría C4/D2): «Regenerar la URL» del aviso. La URL
     * anterior deja de valer en el momento; la nueva se pega otra vez en el panel del proveedor.
     */
    public function rotateWebhookToken(Request $request, string $channel, RotateWebhookUrlToken $rotate): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = ChannelAccount::findByPublicId($channel) ?? abort(404);
        if (! in_array($account->provider, self::PROVIDERS, true) || $account->status === 'disconnected') {
            abort(404);
        }
        $url = $rotate->handle($account, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => ChannelAccountPresenter::present($account), 'webhook' => ['url' => $url, 'needs_manual' => true]]);
    }

    /**
     * @param  callable(): array{amount: float|null, currency: string|null}  $check
     * @return array{amount: float|null, currency: string|null}
     */
    private function checked(callable $check): array
    {
        try {
            return $check();
        } catch (SmsSetupFailed $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
    }

    /**
     * El saldo solo para mostrarlo (Infobip en la moneda de la cuenta, BulkGate en créditos).
     *
     * @param  array{amount: float|null, currency: string|null}  $balance
     * @return array{amount: float|null, currency: string|null, checked_at: string}|null
     */
    private static function balanceConfig(array $balance): ?array
    {
        return $balance['amount'] !== null ? $balance + ['checked_at' => now()->toIso8601String()] : null;
    }

    private function created(ChannelAccount $account): JsonResponse
    {
        return response()->json([
            'data' => ChannelAccountPresenter::present($account),
            'webhook' => ['url' => WebhookUrlToken::url($account, $account->provider), 'needs_manual' => true],
        ], 201);
    }

    private function country(): string
    {
        return strtoupper((string) ($this->current->get()->country ?: 'CO'));
    }
}
