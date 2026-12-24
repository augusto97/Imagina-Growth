<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Billing\Support\PlatformSending;
use App\Domain\Connections\Actions\DisconnectConnection;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Providers\ProviderRegistry;
use App\Domain\Messaging\Actions\CheckApiEmailAccount;
use App\Domain\Messaging\Actions\ConnectWhatsAppNumber;
use App\Domain\Messaging\Actions\CreateChannelAccount;
use App\Domain\Messaging\Actions\ReconnectWhatsAppFromMeta;
use App\Domain\Messaging\Actions\RestrictWhatsAppAccount;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\ImaginaWhatsDriver;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Channels\Drivers\SesDriver;
use App\Domain\Messaging\Channels\Drivers\TwilioSmsDriver;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsAuthorization;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsClient;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsContactNames;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsError;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSetup;
use App\Domain\Messaging\Channels\Sms\SmsBalance;
use App\Domain\Messaging\Channels\Sms\SmsSender;
use App\Domain\Messaging\Channels\Sms\TwilioApi;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Email\ApiEmailProviders;
use App\Domain\Messaging\Email\Mailbox\GmailConfirmation;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\CheckImaginaWhatsNumber;
use App\Domain\Messaging\Jobs\FillImaginaWhatsContactNames;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Messaging\Support\EmailDomain;
use App\Domain\Messaging\Support\SesClientFactory;
use App\Domain\Messaging\Support\SesEventSetup;
use App\Domain\Messaging\Support\UnofficialWhatsApp;
use App\Domain\Messaging\Support\WabaSubscription;
use App\Domain\Messaging\Support\WhatsAppNumberHealth;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Net\SafeUrl;
use App\Support\Phone\Phone;
use App\Support\Tenancy\CurrentWorkspace;
use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Configuración → Canales (M07): cuentas de correo (SES con asistente de
 * dominio, o SMTP), WhatsApp oficial (manual aquí; Embedded Signup con un clic en
 * Connections\Http\WhatsAppSignupController), WhatsApp no oficial —Zender e Imagina Whats— (con el aviso de
 * riesgo que acepta el owner) y SMS (Twilio). Messenger e Instagram se conectan en
 * SocialChannelController (Fase 5) o con un clic desde Conexiones → Meta.
 */
final class ChannelController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET /api/w/{ws}/channels */
    public function index(ProviderRegistry $providers): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');
        // El chat de la web y los avisos del navegador (una cuenta por sitio) se manejan desde «En tu web», no desde Canales; las direcciones que
        // reciben correos (0.96.0), en su propia parte.
        $accounts = ChannelAccount::query()->sends()->where('status', '!=', 'disconnected')->whereNotIn('channel', [Channel::Web->value, Channel::Push->value, Channel::LinkedIn->value])->orderBy('channel')->orderByDesc('is_default')->orderBy('created_at')->get();
        $platformEmail = PlatformSending::emailAllowed($this->current->get());

        return response()->json([
            'data' => $accounts->map(fn (ChannelAccount $a) => ChannelAccountPresenter::present($a))->values(),
            'meta' => [
                // Con un clic (Conexiones): la SPA pide el state y los datos del SDK en connections/meta_whatsapp/start.
                'embedded_signup' => ['configured' => $providers->configured(ConnectionProvider::MetaWhatsApp), 'missing' => $providers->for(ConnectionProvider::MetaWhatsApp)->missing()],
                'meta_login' => ['configured' => $providers->configured(ConnectionProvider::Meta), 'missing' => $providers->for(ConnectionProvider::Meta)->missing()],
                // 0.67.0: false = la plataforma solo ofrece WhatsApp oficial (sin Zender ni Imagina Whats en Conexiones).
                'unofficial_whatsapp' => UnofficialWhatsApp::enabled(),
                'zender_caps' => ['hourly' => (int) config('igr-messaging.zender.hourly_cap'), 'daily' => (int) config('igr-messaging.zender.daily_cap')],
                'imagina_whats' => [
                    'url' => rtrim((string) config('igr-messaging.imagina_whats.url'), '/'),
                    'caps' => ['hourly' => (int) config('igr-messaging.imagina_whats.hourly_cap'), 'daily' => (int) config('igr-messaging.imagina_whats.daily_cap')],
                    'abilities' => array_values((array) config('igr-messaging.imagina_whats.abilities')),
                    'optional_abilities' => array_values((array) config('igr-messaging.imagina_whats.optional_abilities')),
                    // 0.34.0 (A14): conectar con la autorización de Imagina Whats, sin copiar la clave.
                    'oauth' => ImaginaWhatsAuthorization::configured(),
                ],
                // Si el plan incluye correo por la cuenta de SES de la plataforma (S3); si no, solo SMTP propio.
                'platform_email' => $platformEmail,
                // 0.58.0 correo: los proveedores que se pueden conectar por canal (SES solo con el correo de la plataforma).
                'providers' => [
                    'email' => array_values(array_merge($platformEmail ? ['ses'] : [], ApiEmailProviders::ALL, ['smtp'])),
                    'sms' => ['twilio', 'infobip', 'bulkgate'],
                ],
            ],
        ]);
    }

    /** POST /api/w/{ws}/channels/email — SES (con dominio) o SMTP. */
    public function storeEmail(Request $request, SesDriver $ses, SesEventSetup $setup): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'provider' => ['required', Rule::in(['ses', 'smtp'])],
            'display_name' => ['nullable', 'string', 'max:120'],
            'from_email' => ['required', 'email:rfc', 'max:190'],
            'from_name' => ['required', 'string', 'max:120'],
            'reply_to' => ['nullable', 'email:rfc', 'max:190'],
            'host' => ['required_if:provider,smtp', 'nullable', 'string', 'max:190'],
            'port' => ['required_if:provider,smtp', 'nullable', 'integer', 'between:1,65535'],
            'username' => ['nullable', 'string', 'max:190'],
            'password' => ['nullable', 'string', 'max:500'],
            'encryption' => ['nullable', Rule::in(['tls', 'ssl', 'none'])],
        ]);
        if ($data['provider'] === 'smtp' && ($problem = SafeUrl::hostProblem((string) ($data['host'] ?? ''))) !== null) {
            throw ValidationException::withMessages(['host' => $problem]);
        }
        $domain = strtolower(substr((string) strrchr($data['from_email'], '@'), 1));
        $config = array_filter([
            'from_email' => $data['from_email'], 'from_name' => $data['from_name'], 'reply_to' => $data['reply_to'] ?? null, 'domain' => $domain,
            'host' => $data['host'] ?? null, 'port' => $data['port'] ?? null, 'username' => $data['username'] ?? null,
            'password' => $data['password'] ?? null, 'encryption' => $data['encryption'] ?? null,
        ], fn ($v) => $v !== null);
        $events = null;
        if ($data['provider'] === 'ses') {
            if (! PlatformSending::emailAllowed($this->current->get())) {
                throw ValidationException::withMessages(['provider' => PlatformSending::message()]);
            }
            // Sin las credenciales de SES de la plataforma, el SDK lanzaba CredentialsException y la API respondía 500.
            if (! app(SesClientFactory::class)->configured()) {
                throw ValidationException::withMessages(['provider' => __('Esta instalación todavía no tiene Amazon SES configurado. Conecta tu correo por SMTP o pide a quien administra la plataforma que configure SES.')]);
            }
            // F5: la identidad del dominio se crea con el configuration set y todo envío sale por él; se prepara antes
            // (idempotente). Sin él SES rechaza; sin su destino de eventos el canal funciona pero sin rebotes ni quejas.
            $events = $setup->ensure();
            if ($events['status'] === 'error') {
                throw ValidationException::withMessages(['provider' => self::sesProblem($events['message'])]);
            }
            try {
                $config['dkim_tokens'] = $ses->ensureDomainIdentity($domain);
            } catch (CredentialsException) {
                throw ValidationException::withMessages(['provider' => __('Las credenciales de Amazon SES de la plataforma no son válidas. Avisa a quien administra la plataforma.')]);
            } catch (AwsException $e) {
                throw ValidationException::withMessages(['from_email' => __('Amazon SES no aceptó el dominio: :msg', ['msg' => $e->getAwsErrorMessage() ?: $e->getMessage()])]);
            }
        }
        $account = $this->create(Channel::Email, $data['provider'], $data['display_name'] ?? $data['from_name'], $config, $domain, $domain,
            $data['provider'] === 'smtp' ? 'active' : 'pending');
        $this->audit->handle('channel.created', $account, ['provider' => $data['provider'], 'domain' => $domain], $account->workspace_id);

        return response()->json(['data' => ChannelAccountPresenter::present($account), 'dns' => app(EmailDomain::class)->records($account),
            'ses_events' => $events !== null ? ['status' => $events['status'], 'message' => $events['message']] : null], 201);
    }

    /** GET /api/w/{ws}/channels/{id}/dns — verifica los registros en vivo y activa el dominio. */
    public function dns(string $channel, EmailDomain $domain, SesDriver $ses): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');
        $account = $this->find($channel);
        abort_unless($account->channel === Channel::Email, 404);
        // 0.58.0 correo: el proveedor verifica el dominio en su panel; aquí, lo que dice su API y el DMARC.
        if (ApiEmailProviders::is($account->provider)) {
            $checked = app(CheckApiEmailAccount::class)->domain($account);

            return response()->json(ApiEmailResponse::dns($account->fresh() ?? $account, $checked['records'], $checked['provider_domain'], $checked['verified']));
        }
        $records = $domain->records($account, true);
        $sesStatus = null;
        if ($account->provider === 'ses') {
            try {
                $sesStatus = $ses->dkimStatus((string) $account->credential('domain'));
            } catch (AwsException) {
                $sesStatus = null;
            }
        }
        $required = array_filter($records, fn (array $r) => $r['required']);
        $dnsOk = $required !== [] && array_reduce($required, fn (bool $ok, array $r) => $ok && $r['ok'] === true, true);
        // SES tiene la última palabra sobre DKIM; DMARC lo pedimos aparte (Gmail y Yahoo, cumplimiento.md §8).
        $verified = $account->provider === 'smtp' || ($dnsOk && $sesStatus === 'SUCCESS');
        if ($verified && $account->status === 'pending') {
            $account->forceFill(['status' => 'active', 'warmup_started_at' => $account->warmup_started_at ?? now(), 'last_error' => null])->save();
            $this->ensureDefault($account);
        }

        return response()->json(['data' => ChannelAccountPresenter::present($account->fresh() ?? $account), 'records' => $records, 'ses_status' => $sesStatus, 'verified' => $verified]);
    }

    /** POST /api/w/{ws}/channels/whatsapp/manual — WABA, número y token permanente. */
    public function whatsappManual(Request $request, ConnectWhatsAppNumber $connect): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'waba_id' => ['required', 'string', 'regex:/^\d{5,30}$/'],
            'phone_number_id' => ['required', 'string', 'regex:/^\d{5,30}$/'],
            'access_token' => ['required', 'string', 'min:20', 'max:1000'],
            'display_name' => ['nullable', 'string', 'max:120'],
        ]);

        $account = $connect->handle(
            ['waba_id' => $data['waba_id'], 'phone_number_id' => $data['phone_number_id'], 'access_token' => $data['access_token'], 'connected_via' => 'manual'],
            $data['display_name'] ?? null,
        );
        // 0.69.0: sin suscribir la cuenta a los avisos, el número envía pero lo que te escriben no llega a la bandeja.
        $warning = WabaSubscription::problem(WabaSubscription::ensure($data['waba_id'], $data['access_token']));
        if ($warning !== null) {
            $account->forceFill(['last_error' => mb_substr($warning, 0, 500)])->save();
        }

        return response()->json(['data' => ChannelAccountPresenter::present($account->fresh() ?? $account), 'warning' => $warning], 201);
    }

    /**
     * POST /api/w/{ws}/channels/whatsapp/zender — solo el owner, aceptando el riesgo (cumplimiento.md §5.2). El secreto
     * del aviso lo genera Zender (Herramientas → Webhooks → «Copiar el secreto del webhook»): se pega después, con la URL
     * de la cuenta ya creada (`zenderWebhook`). Antes el hub inventaba uno que Zender no tenía dónde recibir.
     */
    public function zender(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        UnofficialWhatsApp::ensureEnabled();
        abort_unless($this->current->role() === WorkspaceRole::Owner, 403, __('Solo el dueño del espacio de trabajo puede activar la conexión no oficial.'));
        $data = $request->validate([
            'base_url' => ['required', 'url:https', 'max:300'],
            'api_secret' => ['required', 'string', 'max:300'],
            'account_id' => ['required', 'string', 'max:190'],
            'phone' => ['required', 'string', 'max:30'],
            'display_name' => ['nullable', 'string', 'max:120'],
            'accept_risk' => ['accepted'],
        ]);
        if (($problem = SafeUrl::problem($data['base_url'])) !== null) {
            throw ValidationException::withMessages(['base_url' => $problem]);
        }
        $phone = Phone::toE164($data['phone'], strtoupper((string) ($this->current->get()->country ?: 'CO')));
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => __('Escribe un número de WhatsApp válido.')]);
        }
        $account = $this->create(Channel::WhatsApp, ChannelAccount::ZENDER, $data['display_name'] ?? __('WhatsApp (no oficial)'), [
            'base_url' => $data['base_url'], 'api_secret' => $data['api_secret'], 'account_id' => $data['account_id'],
        ], $data['account_id'], $phone, 'active');
        $account->forceFill(['risk_accepted_at' => now(), 'risk_accepted_by' => (string) $request->user()?->getAuthIdentifier()])->save();
        $this->audit->handle('channel.zender_risk_accepted', $account, ['caps' => ['hourly' => config('igr-messaging.zender.hourly_cap'), 'daily' => config('igr-messaging.zender.daily_cap')]], $account->workspace_id);

        return response()->json(['data' => ChannelAccountPresenter::present($account)], 201);
    }

    /**
     * POST /api/w/{ws}/channels/{id}/zender-webhook {secret} — el secreto del webhook que el dueño creó en Zender con la
     * URL de la cuenta. Zender lo genera y lo manda en cada aviso (campo `secret`); se guarda cifrado y desde ahí se
     * aceptan solo los avisos que lo traen.
     */
    public function zenderWebhook(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel);
        abort_unless($account->provider === ChannelAccount::ZENDER, 404);
        $data = $request->validate([
            'secret' => ['required', 'string', 'min:8', 'max:255', 'regex:/^\S+$/'],
        ], [], ['secret' => __('secreto')]);
        $account->mergeConfig(['webhook_secret' => trim((string) $data['secret']), 'webhook_secret_at' => now()->toIso8601String()]);
        $account->save();
        $this->audit->handle('channel.zender_webhook_secret', $account, [], $account->workspace_id);

        return response()->json(['data' => ChannelAccountPresenter::present($account)]);
    }

    /**
     * POST /api/w/{ws}/channels/whatsapp/imagina-whats/authorize — conectar sin copiar la clave (0.34.0, A14): la URL
     * de la autorización de Imagina Whats para esta persona. Vuelve por /oauth/imagina-whats/callback y, después,
     * `authorized: true` reemplaza a la clave en `check` y en la conexión.
     */
    public function imaginaWhatsAuthorize(Request $request, ImaginaWhatsAuthorization $authorization): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        UnofficialWhatsApp::ensureEnabled();
        if (! ImaginaWhatsAuthorization::configured()) {
            return response()->json(['message' => __('Conectar Imagina Whats sin copiar la clave todavía no está disponible. Pega la clave de API.')], 422);
        }

        return response()->json(['url' => $authorization->start($this->current->id(), (string) $request->user()?->getAuthIdentifier())]);
    }

    /**
     * POST /api/w/{ws}/channels/whatsapp/imagina-whats/check — con la clave de API (o `authorized` después de autorizar): la
     * cuenta de Imagina Whats, los permisos que le faltan y los números que puede usar. No guarda nada.
     */
    public function imaginaWhatsCheck(Request $request, ImaginaWhatsSetup $setup, ImaginaWhatsAuthorization $authorization): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        UnofficialWhatsApp::ensureEnabled();
        $data = $request->validate([
            'api_key' => ['required_without:authorized', 'nullable', 'string', 'min:10', 'max:300'],
            'authorized' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $this->inspectImaginaWhats($setup, $this->imaginaWhatsKey($request, $authorization, $data))]);
    }

    /**
     * POST /api/w/{ws}/channels/whatsapp/imagina-whats — solo el owner, aceptando el riesgo (cumplimiento.md §5.2). El
     * número debe estar conectado en Imagina Whats. Registra el webhook firmado de los entrantes y estados; si falla
     * (p. ej. el panel no es público), la cuenta queda activa para enviar con el motivo en `last_error`.
     */
    public function imaginaWhats(Request $request, ImaginaWhatsSetup $setup, ImaginaWhatsAuthorization $authorization): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        UnofficialWhatsApp::ensureEnabled();
        abort_unless($this->current->role() === WorkspaceRole::Owner, 403, __('Solo el dueño del espacio de trabajo puede activar la conexión no oficial.'));
        $data = $request->validate([
            'api_key' => ['required_without:authorized', 'nullable', 'string', 'min:10', 'max:300'],
            'authorized' => ['sometimes', 'boolean'],
            'wa_account_id' => ['required', 'integer', 'min:1'],
            'display_name' => ['nullable', 'string', 'max:120'],
            'accept_risk' => ['accepted'],
        ]);
        $apiKey = $this->imaginaWhatsKey($request, $authorization, $data);
        $info = $this->inspectImaginaWhats($setup, $apiKey);
        if ($info['missing'] !== []) {
            throw ValidationException::withMessages(['api_key' => __('A la clave de API le faltan estos permisos en Imagina Whats: :list.', ['list' => implode(', ', $info['missing'])])]);
        }
        $number = collect($info['numbers'])->firstWhere('id', (int) $data['wa_account_id']);
        if ($number === null) {
            throw ValidationException::withMessages(['wa_account_id' => __('Ese número no está en la cuenta de Imagina Whats de esta clave.')]);
        }
        if ($number['status'] !== 'connected' || ! $number['enabled']) {
            throw ValidationException::withMessages(['wa_account_id' => __('Ese número no está conectado en Imagina Whats. Vincúlalo allá (QR o código) y vuelve a intentarlo.')]);
        }
        $externalId = (string) $number['id'];
        // El nombre de los contactos del negocio (0.36.4): una clave nueva vuelve a intentar desde cero.
        $config = ['api_key' => $apiKey, 'wa_account_id' => $externalId, 'contact_names' => array_filter(ImaginaWhatsContactNames::onConnect(! in_array('contacts.view', $info['optional_missing'], true)), fn ($v) => $v !== null)];
        // Al volver a conectar el mismo número es la misma cuenta, con su historial (0.77.0); si allá vincularon otro, es una nueva.
        $account = ChannelAccount::previous(ChannelAccount::IMAGINA_WHATS, $externalId);
        if ($account?->status === 'disconnected' && ChannelAccount::digits($account->identity) !== ChannelAccount::digits($number['phone'])) {
            $account = null;
        }
        if ($account !== null) {
            $account->mergeConfig($config);
            $account->forceFill(['identity' => $number['phone'] ?? $account->identity, 'display_name' => mb_substr($data['display_name'] ?? $account->display_name, 0, 120), 'status' => 'active'])->save();
        } else {
            $account = $this->create(Channel::WhatsApp, ChannelAccount::IMAGINA_WHATS, $data['display_name'] ?? ($number['name'] ?? __('WhatsApp (Imagina Whats)')), $config, $externalId, $number['phone'], 'active');
        }
        $account->forceFill(['risk_accepted_at' => now(), 'risk_accepted_by' => (string) $request->user()?->getAuthIdentifier()])->save();
        $problem = $setup->registerWebhook($account);
        $account->forceFill(['last_error' => $problem])->save();
        $via = is_string($data['api_key'] ?? null) && $data['api_key'] !== '' ? 'key' : 'authorization';
        if ($via === 'authorization') {
            $authorization->forget($this->current->id(), (string) $request->user()?->getAuthIdentifier());
        }
        $this->audit->handle('channel.imagina_whats_risk_accepted', $account, ['caps' => $account->unofficialCaps(), 'webhook' => $problem === null, 'via' => $via], $account->workspace_id);
        // Con el permiso de los contactos, los nombres de quienes ya escribieron se buscan ya (0.36.4), no en la próxima hora.
        if (! ImaginaWhatsContactNames::denied($account)) {
            FillImaginaWhatsContactNames::dispatch($account->workspace_id, $account->id);
        }

        return response()->json(['data' => ChannelAccountPresenter::present($account->refresh()), 'webhook_problem' => $problem], 201);
    }

    /**
     * POST /api/w/{ws}/channels/sms/twilio. El remitente (`From` de Twilio) es un número (E.164), un código corto o un
     * nombre alfanumérico de 3 a 11 caracteres (`SmsSender`, 0.69.9: antes un nombre o un código corto se perdía y la
     * cuenta quedaba sin remitente): https://www.twilio.com/docs/messaging/api/message-resource. La respuesta trae la
     * URL que se pega en el número de Twilio para recibir las respuestas y las bajas (`webhook`).
     */
    public function twilio(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'account_sid' => ['required', 'string', 'regex:/^AC[a-f0-9]{32}$/i'],
            'auth_token' => ['required', 'string', 'min:16', 'max:200'],
            'from' => ['required_without:messaging_service_sid', 'nullable', 'string', 'max:30'],
            'messaging_service_sid' => ['nullable', 'string', 'regex:/^MG[a-f0-9]{32}$/i'],
            'display_name' => ['nullable', 'string', 'max:120'],
        ]);
        $from = null;
        if (isset($data['from']) && trim((string) $data['from']) !== '') {
            $sender = SmsSender::parse((string) $data['from'], strtoupper((string) ($this->current->get()->country ?: 'CO')))
                ?? throw ValidationException::withMessages(['from' => __('Escribe tu número de Twilio, un código corto o un nombre de 3 a 11 letras y números (sin espacios).')]);
            $from = $sender['value'];
        } elseif (! isset($data['messaging_service_sid'])) {
            throw ValidationException::withMessages(['from' => __('Escribe el remitente o el Messaging Service SID.')]);
        }
        // Se prueba antes de guardar, sin enviar nada (0.80.0).
        $balance = SmsChannelController::checked(fn () => TwilioApi::check($data['account_sid'], $data['auth_token']));
        $account = $this->create(Channel::Sms, 'twilio', $data['display_name'] ?? 'SMS', array_filter([
            'account_sid' => $data['account_sid'], 'auth_token' => $data['auth_token'], 'from' => $from, 'messaging_service_sid' => $data['messaging_service_sid'] ?? null,
            'balance' => SmsBalance::next(null, $balance, CarbonImmutable::now()),
        ]), $from ?? ($data['messaging_service_sid'] ?? null), $from, 'active');
        $this->audit->handle('channel.created', $account, ['provider' => 'twilio'], $account->workspace_id);

        return response()->json([
            'data' => ChannelAccountPresenter::present($account),
            'webhook' => ['url' => TwilioSmsDriver::webhookUrl($account), 'needs_manual' => true],
        ], 201);
    }

    /** PATCH /api/w/{ws}/channels/{id} */
    public function update(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel);
        $data = $request->validate([
            'display_name' => ['sometimes', 'string', 'max:120'],
            'is_default' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(['active', 'paused'])],
            'from_name' => ['sometimes', 'string', 'max:120'],
            'reply_to' => ['sometimes', 'nullable', 'email:rfc', 'max:190'],
        ]);
        if (isset($data['status']) && $data['status'] === 'active' && $account->status === 'pending') {
            throw ValidationException::withMessages(['status' => __('Primero verifica el dominio o termina la conexión.')]);
        }
        // Meta todavía lo está reconectando (0.75.0): «Activar» quita la pausa y vuelve a activo cuando Meta termine.
        if (($data['status'] ?? null) === 'active' && $account->reconnectingSince() !== null) {
            $data['status'] = ChannelAccount::RECONNECTING;
        }
        $account->fill(array_intersect_key($data, array_flip(['display_name', 'status'])));
        if ($account->channel === Channel::Email) {
            $account->mergeConfig(array_intersect_key($data, array_flip(['from_name', 'reply_to'])));
        }
        $account->save();
        if (($data['is_default'] ?? false) === true) {
            ChannelAccount::query()->where('channel', $account->channel->value)->whereKeyNot($account->id)->update(['is_default' => false]);
            $account->forceFill(['is_default' => true])->save();
        }
        $this->audit->handle('channel.updated', $account, array_diff_key($data, ['reply_to' => true]), $account->workspace_id);

        return response()->json(['data' => ChannelAccountPresenter::present($account)]);
    }

    /**
     * DELETE /api/w/{ws}/channels/{id} — se desconecta y se borran sus credenciales; el historial y los ajustes quedan
     * para cuando se vuelva a conectar (0.77.0, `ChannelAccount::configToKeep`). Si la
     * cuenta se conectó con un clic y nadie más usa esa conexión de WhatsApp, también se revoca (la cuenta deja
     * de mandar sus webhooks a la app).
     */
    public function destroy(string $channel, DisconnectConnection $disconnect, ImaginaWhatsSetup $setup): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel, orMailbox: true);
        $connection = $account->linkedConnection();
        if ($account->provider === ChannelAccount::IMAGINA_WHATS) {
            $setup->forget($account); // el webhook de Imagina Whats deja de avisar (si falla, el hub responde 410)
        }
        // 0.71.1: lo quitó una persona (`removed_at`), así la bandeja no avisa que «se desconectó».
        $account->forceFill(['status' => 'disconnected', 'is_default' => false, 'oauth_connection_id' => null, 'last_error' => null, 'removed_at' => now(),
            'config' => $account->configToKeep()])->save();
        if ($connection !== null && $connection->provider === ConnectionProvider::MetaWhatsApp
            && ! ChannelAccount::query()->where('oauth_connection_id', $connection->id)->where('status', '!=', 'disconnected')->exists()) {
            $disconnect->handle($connection, byPerson: true);
        }
        if (($box = Mailboxes::of($account)) !== null) {
            GmailConfirmation::forget($box); // 0.96.0: el código de Gmail ya no sirve de nada
        }
        $this->audit->handle('channel.disconnected', $account, ['provider' => $account->provider], $account->workspace_id);

        return response()->json(['ok' => true]);
    }

    /** POST /api/w/{ws}/channels/{id}/sync — «Comprobar conexión»: avisos de Meta, calidad del número y plantillas. */
    public function sync(string $channel, MetaCloudDriver $meta, DriverRegistry $drivers, ImaginaWhatsSetup $setup, ReconnectWhatsAppFromMeta $reconnect, ChannelHealth $health): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $account = $this->find($channel);
        $social = $drivers->for($account->provider);
        if ($social instanceof MetaSocialDriver) {
            // Messenger e Instagram: no hay plantillas; se vuelve a comprobar la conexión.
            return response()->json(['data' => ChannelAccountPresenter::present(SocialChannelController::check($account, $social)), 'templates' => 0]);
        }
        if ($account->provider === ChannelAccount::IMAGINA_WHATS) {
            return response()->json(['data' => ChannelAccountPresenter::present($this->checkImaginaWhats($account, $setup)), 'templates' => 0]);
        }
        // SMS: se vuelve a probar la cuenta y se lee el saldo (0.58.0 Infobip y BulkGate, 0.80.0 Twilio).
        if (in_array($account->provider, SmsBalance::PROVIDERS, true)) {
            return response()->json(['data' => ChannelAccountPresenter::present(SmsChannelController::check($account)), 'templates' => 0]);
        }
        // 0.58.0 correo: «Comprobar conexión» registra otra vez el aviso (webhook) y revisa el dominio.
        if (ApiEmailProviders::is($account->provider)) {
            $checked = app(CheckApiEmailAccount::class)->check($account);

            return response()->json(ApiEmailResponse::checked($account->fresh() ?? $account, $checked['webhook'], $checked['records'], $checked['provider_domain'], $checked['verified']));
        }
        // SMTP, SES o Zender con problemas (0.77.0): solo un envío dice si ya funciona, así que se vuelve a intentar.
        if ($account->provider !== 'meta_cloud' && $account->problem !== null) {
            $health->retry($account);

            return response()->json(['data' => ChannelAccountPresenter::present($account), 'templates' => 0]);
        }
        abort_unless($account->provider === 'meta_cloud', 422, __('Solo las cuentas de WhatsApp oficial tienen plantillas.'));
        if ($account->reconnectingSince() !== null) {
            $reconnect->check($account); // ¿Meta ya lo reconectó? (0.75.0)
        }
        try {
            $info = $meta->phoneInfo($account);
            $account->forceFill(['quality_rating' => $info['quality_rating'], 'messaging_limit_tier' => $info['messaging_limit_tier'], 'identity' => $info['display_phone_number'] ?? $account->identity])->save();
            // La cuenta se vuelve a suscribir a los avisos de Meta (0.77.0): el aviso de la tarjeta solo se quita si quedó suscrita.
            // Un número que Meta no activó sigue con su motivo hasta que de verdad funcione en la API.
            $problem = WabaSubscription::problem(WabaSubscription::ensure((string) $account->credential('waba_id'), (string) $account->credential('access_token')));
            if ($account->status !== 'error') {
                $account->forceFill(['last_error' => $problem !== null ? mb_substr($problem, 0, 500) : null])->save();
            } elseif ($meta->liveOnApi($account) === true) {
                $account->forceFill(['status' => 'active', 'last_error' => $problem !== null ? mb_substr($problem, 0, 500) : null])->save();
                $this->ensureDefault($account);
            }
            $count = $meta->syncTemplates($account);
            if ($account->restriction !== null) {
                app(RestrictWhatsAppAccount::class)->recheck($account, $meta); // ¿Meta ya la levantó? (0.77.0)
            }
            if ($account->problem !== null && ! WhatsAppNumberHealth::recheck($account, $meta) && $meta->canSend($account) !== 'BLOCKED') {
                $health->retry($account); // Meta no lo tiene bloqueado (0.77.0): el próximo envío dirá si ya funciona
            }
        } catch (RuntimeException $e) {
            $message = $account->withAdvice($e->getMessage());
            $account->forceFill(['last_error' => $message])->save();
            throw ValidationException::withMessages(['account' => $message]);
        }

        return response()->json(['data' => ChannelAccountPresenter::present($account), 'templates' => $count]);
    }

    /**
     * POST /api/w/{ws}/channels/{id}/imagina-whats-webhook {secret} — el webhook que el dueño creó a mano en Imagina
     * Whats (0.43.1), cuando el plan o la clave no dejan crearlo por la API: la tarjeta le muestra la URL y los eventos
     * y aquí pega el secreto que Imagina Whats muestra una sola vez.
     */
    public function imaginaWhatsWebhook(Request $request, string $channel, ImaginaWhatsSetup $setup): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $account = $this->find($channel);
        abort_unless($account->provider === ChannelAccount::IMAGINA_WHATS, 404);
        $data = $request->validate([
            'secret' => ['required', 'string', 'min:8', 'max:255', 'regex:/^\S+$/'],
        ], [], ['secret' => __('secreto')]);
        $setup->useManualWebhook($account, (string) $data['secret']);
        $this->audit->handle('channel.imagina_whats_webhook_manual', $account, [], $account->workspace_id);

        return response()->json(['data' => ChannelAccountPresenter::present($account)]);
    }

    /** POST /api/w/{ws}/channels/{id}/test — mensaje de prueba (modo prueba: sin ventana ni frecuencia). */
    public function test(Request $request, string $channel, MessageDispatcher $dispatcher, SesEventSetup $setup): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $account = $this->find($channel);
        $data = $request->validate([
            'to' => ['required', 'string', 'max:190', $account->channel === Channel::Email ? 'email:rfc' : 'regex:/^[+\d\s()-]{7,20}$/'],
        ]);
        // F5: probar un canal SES también deja listo el configuration set y sus eventos (si faltan, la prueba no saldría).
        $events = null;
        if ($account->provider === 'ses') {
            $events = $setup->ensure();
            if ($events['status'] === 'error') {
                throw ValidationException::withMessages(['to' => self::sesProblem($events['message'])]);
            }
        }
        $workspace = $this->current->get();
        $text = __('Mensaje de prueba de :name desde Imagina Growth. Si lo recibiste, el canal funciona.', ['name' => $workspace->name]);
        $result = $dispatcher->dispatch(new OutboundMessage(
            $workspace->id, null, $account->channel, MessageKind::Transactional, 'system',
            context: ['subject' => __('Prueba de :name', ['name' => $workspace->name]), 'text' => $text],
            channelAccountId: $account->id, to: $data['to'], isTest: true,
        ));

        return response()->json(['status' => $result->status, 'message_id' => $result->messageId !== null ? 'msg_'.$result->messageId : null, 'reason' => $result->reason,
            'ses_events' => $events !== null ? ['status' => $events['status'], 'message' => $events['message']] : null]);
    }

    /** @param array<string, mixed> $config */
    private function create(Channel $channel, string $provider, string $name, array $config, ?string $externalId, ?string $identity, string $status): ChannelAccount
    {
        return app(CreateChannelAccount::class)->handle($this->current->id(), $channel, $provider, $name, $config, $externalId, $identity, $status);
    }

    /**
     * La clave pegada o la que dejó la autorización (solo de esta persona y este espacio de trabajo).
     *
     * @param  array<string, mixed>  $data
     */
    private function imaginaWhatsKey(Request $request, ImaginaWhatsAuthorization $authorization, array $data): string
    {
        if (is_string($data['api_key'] ?? null) && $data['api_key'] !== '') {
            return $data['api_key'];
        }
        $key = ($data['authorized'] ?? false) ? $authorization->key($this->current->id(), (string) $request->user()?->getAuthIdentifier()) : null;
        if ($key === null) {
            throw ValidationException::withMessages(['authorized' => __('La autorización de Imagina Whats venció. Vuelve a conectar con Imagina Whats o pega la clave de API.')]);
        }

        return $key;
    }

    /**
     * @return array{workspace: string|null, credits: float|null, missing: list<string>, optional_missing: list<string>, numbers: list<array{id: int, phone: string|null, name: string|null, status: string, enabled: bool}>}
     */
    private function inspectImaginaWhats(ImaginaWhatsSetup $setup, string $apiKey): array
    {
        try {
            return $setup->inspect($apiKey, strtoupper((string) ($this->current->get()->country ?: 'CO')));
        } catch (ImaginaWhatsError $e) {
            throw ValidationException::withMessages(['api_key' => $e->human()]);
        }
    }

    /** «Comprobar» una cuenta de Imagina Whats: el número sigue conectado allá y la clave sigue valiendo. */
    /**
     * «Revisar» de Imagina Whats: el estado del número y, si está conectado, el aviso de mensajes entrantes otra vez
     * (0.43.1). Antes solo miraba el número y borraba el error aunque el webhook no estuviera: se enviaba, pero no
     * llegaba nada. Registrarlo otra vez lo deja con un secreto que el hub sí conoce, activo y sin repetidos.
     */
    private function checkImaginaWhats(ChannelAccount $account, ImaginaWhatsSetup $setup): ChannelAccount
    {
        $client = ImaginaWhatsClient::for($account);
        $number = $account->credential('wa_account_id');
        if ($client === null || $number === null || ! ctype_digit($number)) {
            throw ValidationException::withMessages(['account' => __('Faltan los datos de Imagina Whats en la cuenta.')]);
        }
        try {
            $info = $client->waAccount((int) $number);
        } catch (ImaginaWhatsError $e) {
            $account->forceFill(['last_error' => mb_substr($e->human(), 0, 500)])->save();
            throw ValidationException::withMessages(['account' => $e->human()]);
        }
        CheckImaginaWhatsNumber::note($account, CheckImaginaWhatsNumber::fault($account, $info), asked: true);
        $status = is_string($info['status'] ?? null) ? $info['status'] : 'unknown';
        $problem = match (true) {
            $status === 'connected' && ($info['is_enabled'] ?? true) !== false => null,
            $status === 'banned' => __('WhatsApp bloqueó este número en Imagina Whats.'),
            $status === 'connected' => __('El número está deshabilitado en Imagina Whats.'),
            default => __('El número no está conectado en Imagina Whats (:status). Vincúlalo otra vez allá.', ['status' => $status]),
        };
        // Un webhook creado a mano (0.43.1) no se toca: rotarle el secreto lo dejaría sin firmar.
        $problem ??= ImaginaWhatsSetup::isManual($account) ? null : $setup->registerWebhook($account);
        // Si lo vincularon con otro celular, se queda con el número de hoy (0.75.0): con él se sabe qué mensajes son suyos.
        $account->forceFill(['last_error' => $problem, 'identity' => ImaginaWhatsDriver::phone($info['phone'] ?? null) ?? $account->identity])->save();

        return $account;
    }

    private function ensureDefault(ChannelAccount $account): void
    {
        app(CreateChannelAccount::class)->ensureDefault($account);
    }

    /** El motivo técnico va para quien administra la plataforma; el cliente no puede arreglarlo. */
    private static function sesProblem(string $detail): string
    {
        return __('Esta instalación no pudo preparar el envío por Amazon SES. Avisa a quien administra la plataforma: :detail', ['detail' => $detail]);
    }

    /** Una dirección que solo recibe correos (0.96.0) se quita aquí, y nada más: lo demás es de las cuentas que envían (`MailboxController`). */
    private function find(string $publicId, bool $orMailbox = false): ChannelAccount
    {
        $account = ChannelAccount::findByPublicId($publicId) ?? abort(404);
        abort_if($account->isMailbox() && ! $orMailbox, 404);

        return $account;
    }
}
