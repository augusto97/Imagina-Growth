<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Actions\ConnectApiEmail;
use App\Domain\Messaging\Email\ApiEmailInput;
use App\Domain\Messaging\Email\ApiEmailProviders;
use App\Domain\Messaging\Email\ApiEmailSetupError;
use App\Domain\Messaging\Email\SvixSignature;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Configuración → Canales → Correo por la cuenta propia del cliente en Brevo, Mailgun, Postmark, Resend o SendGrid
 * (0.58.0, modulos.md M07). SES y SMTP siguen en `ChannelController::storeEmail`; el dominio (`dns`) y «Comprobar
 * conexión» (`sync`) de estas cuentas pasan por `CheckApiEmailAccount` desde `ChannelController`.
 */
final class ApiEmailChannelController
{
    /** Proveedores que tienen la API en EE. UU. o en la UE. */
    private const REGIONAL = [ApiEmailProviders::MAILGUN, ApiEmailProviders::SENDGRID];

    private const DOMAIN_PATTERN = '/^(?=.{3,190}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i';

    /** El ID de un stream de Postmark (letras, números, guion y guion bajo) [verificar] el formato exacto. */
    private const STREAM_PATTERN = '/^[A-Za-z0-9_-]{1,100}$/';

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** POST /api/w/{ws}/channels/email/api */
    public function store(Request $request, ConnectApiEmail $connect): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'provider' => ['required', Rule::in(ApiEmailProviders::ALL)],
            'api_key' => ['required', 'string', 'min:10', 'max:500'],
            'from_email' => ['required', 'email:rfc', 'max:190'],
            'from_name' => ['required', 'string', 'max:120'],
            'reply_to' => ['nullable', 'email:rfc', 'max:190'],
            'display_name' => ['nullable', 'string', 'max:120'],
            'region' => ['nullable', Rule::in(ApiEmailProviders::REGIONS)],
            'signing_key' => ['required_if:provider,'.ApiEmailProviders::MAILGUN, 'nullable', 'string', 'min:10', 'max:200'],
            'webhook_secret' => ['nullable', 'string', 'max:200'],
            'marketing_stream' => ['nullable', 'string', 'regex:'.self::STREAM_PATTERN],
            'sending_domain' => ['nullable', 'string', 'regex:'.self::DOMAIN_PATTERN],
        ], [
            'signing_key.required_if' => __('Pega la «HTTP webhook signing key» de Mailgun (Settings → API Security).'),
        ]);
        $provider = (string) $data['provider'];
        $input = new ApiEmailInput(
            provider: $provider,
            apiKey: trim((string) $data['api_key']),
            fromEmail: (string) $data['from_email'],
            fromName: (string) $data['from_name'],
            replyTo: $data['reply_to'] ?? null,
            region: in_array($provider, self::REGIONAL, true) ? ($data['region'] ?? 'us') : null,
            signingKey: $provider === ApiEmailProviders::MAILGUN ? trim((string) $data['signing_key']) : null,
            webhookSecret: $provider === ApiEmailProviders::RESEND ? self::nullable($data['webhook_secret'] ?? null) : null,
            marketingStream: $provider === ApiEmailProviders::POSTMARK ? self::nullable($data['marketing_stream'] ?? null) : null,
            sendingDomain: $provider === ApiEmailProviders::MAILGUN ? self::nullable(isset($data['sending_domain']) ? strtolower((string) $data['sending_domain']) : null) : null,
        );
        if ($input->webhookSecret !== null && ! SvixSignature::looksValid($input->webhookSecret)) {
            throw ValidationException::withMessages(['webhook_secret' => __('El «Signing secret» de Resend empieza por whsec_. Cópialo completo de Resend → Webhooks.')]);
        }
        if ($input->sendingDomain !== null && ! self::related($input->sendingDomain, $input->domain())) {
            throw ValidationException::withMessages(['sending_domain' => __('El dominio de envío debe ser :domain o un subdominio suyo (por ejemplo mg.:domain).', ['domain' => $input->domain()])]);
        }
        try {
            $connected = $connect->handle($input, $data['display_name'] ?? null);
        } catch (ApiEmailSetupError $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }

        return response()->json(ApiEmailResponse::connected($connected['account'], $connected['records'], $connected['provider_domain'], $connected['webhook']), 201);
    }

    /**
     * POST /api/w/{ws}/channels/{id}/webhook-secret — Resend con una clave «Sending access»: el aviso se crea a mano
     * con la URL de la cuenta (que solo existe después de conectar) y aquí se pega su «Signing secret».
     */
    public function webhookSecret(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = ChannelAccount::findByPublicId($channel) ?? abort(404);
        if ($account->provider !== ApiEmailProviders::RESEND) {
            throw ValidationException::withMessages(['secret' => __('Solo las cuentas de Resend reciben el secreto del aviso a mano.')]);
        }
        $data = $request->validate(['secret' => ['required', 'string', 'max:200']]);
        $secret = trim((string) $data['secret']);
        if (! SvixSignature::looksValid($secret)) {
            throw ValidationException::withMessages(['secret' => __('El «Signing secret» de Resend empieza por whsec_. Cópialo completo de Resend → Webhooks.')]);
        }
        $account->mergeConfig(['webhook_secret' => $secret]);
        $account->forceFill(['last_error' => null])->save();
        $this->audit->handle('channel.updated', $account, ['webhook_secret' => 'pegado'], $account->workspace_id);

        return response()->json(['data' => ChannelAccountPresenter::present($account)]);
    }

    /** Mailgun: el dominio de envío es el del remitente, un subdominio suyo o el dominio del que es subdominio. */
    private static function related(string $sending, string $from): bool
    {
        return $sending === $from || str_ends_with($sending, '.'.$from) || str_ends_with($from, '.'.$sending);
    }

    private static function nullable(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === null || $value === '' ? null : $value;
    }
}
