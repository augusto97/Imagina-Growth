<?php

declare(strict_types=1);

namespace App\Domain\Connections\Support;

use App\Domain\Agency\Alerts\AgencyAlerts;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Keys\Support\AiKeyMessages;
use App\Domain\Intelligence\Ai\Keys\Support\AiKeyStatus;
use App\Domain\Intelligence\Ai\Keys\Support\AiProviders;
use App\Domain\Messaging\Channels\Sms\SmsBalance;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\WhatsAppRestriction;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Sheets\Exports\ExportNames;
use App\Domain\Sheets\Exports\ExportProblems;
use App\Domain\Sheets\Exports\ExportScope;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Avisos de conexiones por vencer o caídas (lote 4, docs/auditoria-2026-11.md §6):
 *
 * - **Conexiones OAuth** que vencen de verdad (con `expires_at` y sin refresh token: los tokens de usuario de Meta;
 *   Google se renueva solo y el usuario del sistema de Meta y TikTok no vencen): aviso 7 días y 1 día antes.
 * - **Conexiones que quedaron `expired`** (Google `invalid_grant`, Meta `is_valid = false`, o con la fecha pasada).
 * - **Cuentas de canal que Meta desconectó** (`account_update`: se dejó de compartir la cuenta o se quitó la app;
 *   DisconnectWhatsAppFromMeta).
 * - **Números que Meta no termina de reconectar** tras un cambio de celular, a las `meta.reconnect.alert_hours` horas
 *   (0.75.0, ReconnectWhatsAppFromMeta): antes no se avisa, porque casi siempre vuelven solos en minutos.
 * - **Un canal que dejó de enviar** (0.77.0, ChannelHealth): la clave, el permiso, el saldo, una suspensión o el celular
 *   desvinculado; y otra vez cuando vuelve a funcionar. Si se cae y vuelve varias veces en la misma hora, se avisa una vez.
 * - **Lo que Meta le prohibió a la cuenta de WhatsApp** (0.77.0, WhatsAppRestriction) y cuándo se levantó.
 * - **La clave de IA del negocio** (0.77.0, AiKeyStatus): sin saldo, revocada, sin permiso o sin el modelo elegido; y otra
 *   vez cuando vuelve a servir. Nunca lleva la clave ni el detalle técnico del proveedor.
 * - **Una página de Facebook o una cuenta de LinkedIn que dejó de traer leads** (0.80.0, LeadSourceHealth): el motivo y el
 *   botón a Leads de anuncios.
 * - **A una dirección de correo dejó de llegarle lo de siempre** (0.96.0, MailSilence): con dónde mirar el reenvío, y otra vez cuando vuelve.
 * - **Queda poco saldo en la cuenta de SMS** (0.80.0, SmsBalance): menos de lo que se gasta en una semana.
 * - **Otro asistente contesta un número de WhatsApp** (0.87.0, OtherAssistant): el agente de IA de Meta, por ejemplo, se quedó
 *   con los chats; y otra vez cuando vuelven a llegar. El número funciona: no es una falla y no toca `alert_state`.
 *
 * El correo va a dueños y administradores del espacio de trabajo **una vez por cambio de estado**
 * (`alert_state`): `expires_7d` → `expires_1d` → `expired`, y se limpia cuando vuelve a estar bien. El Inicio y
 * Conexiones muestran `problems()` con el botón «Reconectar». Lo revisa `igr:connections:check` cada noche y, al
 * momento, `ConnectionTokens::markExpired`.
 *
 * Si el negocio es de una agencia, lo que se cae y lo que vuelve también lo sabe ella (0.87.0, `AgencyAlerts`): a su gente le llega junto
 * con lo de los demás clientes en vez de un correo por cada uno.
 */
class ConnectionAlerts
{
    public const EXPIRES_7D = 'expires_7d';

    public const EXPIRES_1D = 'expires_1d';

    public const EXPIRED = 'expired';

    public const DISCONNECTED = 'disconnected';

    public const RECONNECTING = ChannelAccount::RECONNECTING;

    /** El canal no envía por culpa de la cuenta. */
    public const PROBLEM = 'problem';

    public const PROBLEM_OK = 'problem_ok';

    /** A una dirección del negocio dejaron de llegarle correos (0.96.0). Es el problema de una cuenta que recibe: las demás son `PROBLEM`. */
    public const MAIL_QUIET = 'mail_quiet';

    public const MAIL_BACK = 'mail_back';

    /** Dónde se prueba si vuelven a llegar. */
    private const RECEIVING = 'conexiones?tarjeta=email&correo=recibir';

    /** Meta restringió la cuenta de WhatsApp. */
    public const RESTRICTED = 'restricted';

    public const RESTRICTED_OK = 'restricted_ok';

    public const AI_KEY = 'ai_key';

    public const AI_KEY_OK = 'ai_key_ok';

    /** Una página o cuenta de anuncios dejó de traer leads. */
    public const LEADS = 'lead_ads';

    /** En la cuenta de SMS queda menos de lo que se gasta en una semana. */
    public const LOW_BALANCE = 'low_balance';

    /** Otro asistente contesta los chats del número en Meta. */
    public const OTHER_ASSISTANT = 'other_assistant';

    public const OTHER_ASSISTANT_OK = 'other_assistant_ok';

    /** Una hoja de Google dejó de guardarse (0.90.0). */
    public const SHEET = 'sheet';

    /** Días que una cuenta de canal desconectada por Meta sigue en el aviso si nadie la reconecta. */
    public const CHANNEL_NOTICE_DAYS = 30;

    public function __construct(private readonly CurrentWorkspace $current, private readonly Branding $branding, private readonly AgencyAlerts $agency) {}

    /** Estado que merece aviso, o null si la conexión está bien (o ya se desconectó a propósito). */
    public static function stateOf(OAuthConnection $c, ?CarbonImmutable $now = null): ?string
    {
        if (in_array($c->status, [OAuthConnection::EXPIRED, OAuthConnection::ERROR], true)) {
            return self::EXPIRED;
        }
        $deadline = self::deadline($c);
        if ($c->status !== OAuthConnection::ACTIVE || ! self::expires($c) || $deadline === null) {
            return null;
        }
        $left = $deadline->getTimestamp() - ($now ?? CarbonImmutable::now())->getTimestamp();

        return match (true) {
            $left <= 0 => self::EXPIRED,
            $left <= 86_400 => self::EXPIRES_1D,
            $left <= 7 * 86_400 => self::EXPIRES_7D,
            default => null,
        };
    }

    /**
     * ¿El acceso vence de verdad? Google se renueva solo con el refresh token. LinkedIn también, pero su refresh token
     * vence al año de autorizar (0.66.0): ese día hay que volver a conectar.
     */
    public static function expires(OAuthConnection $c): bool
    {
        if ($c->provider === ConnectionProvider::LinkedIn && $c->secret('refresh_token') !== null) {
            return self::deadline($c) !== null;
        }

        return $c->expires_at !== null && $c->provider !== ConnectionProvider::Google && $c->secret('refresh_token') === null;
    }

    /** Hasta cuándo sirve el acceso sin volver a conectar: el refresh token de LinkedIn, o `expires_at`. */
    public static function deadline(OAuthConnection $c): ?CarbonImmutable
    {
        if ($c->provider === ConnectionProvider::LinkedIn && $c->secret('refresh_token') !== null) {
            $at = $c->asset('linkedin')['refresh_expires_at'] ?? null;
            try {
                return is_string($at) && $at !== '' ? CarbonImmutable::parse($at) : null;
            } catch (Throwable) {
                return null;
            }
        }

        return $c->expires_at !== null ? CarbonImmutable::instance($c->expires_at) : null;
    }

    /** Revisa una conexión y avisa si cambió de estado. Devuelve el estado avisado ahora, o null. */
    public function check(OAuthConnection $connection): ?string
    {
        $state = self::stateOf($connection);
        if ($state === $connection->alert_state) {
            return null;
        }
        $connection->forceFill(['alert_state' => $state, 'alert_sent_at' => $state !== null ? now() : null])->save();
        if ($state === null) {
            return null;
        }
        $workspace = Workspace::query()->find($connection->workspace_id);
        if ($workspace !== null) {
            $staff = str_starts_with($connection->subject, 'staff:');
            $path = match (true) {
                $staff => 'agenda',
                $connection->subject === SheetsConnection::SUBJECT => 'sheets',
                default => 'conexiones',
            };
            $this->send($workspace, $state, $connection->label(), $connection->account_name, self::deadline($connection),
                $state === self::EXPIRED ? $connection->last_error : null, $path, $connection->publicId(), agency: ! $staff);
        }

        return $state;
    }

    /** Todas las conexiones que pueden necesitar aviso, en su espacio de trabajo. @return int avisos enviados */
    public function sweep(?string $workspaceId = null): int
    {
        $sent = 0;
        $query = OAuthConnection::withoutWorkspaceScope()
            ->where(fn ($q) => $q->whereIn('status', [OAuthConnection::EXPIRED, OAuthConnection::ERROR])
                ->orWhere(fn ($w) => $w->where('status', OAuthConnection::ACTIVE)->whereNotNull('expires_at'))
                ->orWhereNotNull('alert_state'))
            ->when($workspaceId !== null, fn ($q) => $q->where('workspace_id', $workspaceId))
            ->orderBy('id');
        foreach ($query->lazyById(100) as $connection) {
            $workspace = Workspace::query()->find($connection->workspace_id);
            if ($workspace !== null && $this->current->run($workspace, fn (): ?string => $this->check($connection)) !== null) {
                $sent++;
            }
        }

        return $sent;
    }

    /** Meta desconectó la cuenta (número de WhatsApp): un aviso, aunque Meta repita el webhook. */
    public function channelDisconnected(ChannelAccount $account): void
    {
        $this->channel($account, self::DISCONNECTED);
    }

    /** Meta lleva horas sin terminar de reconectar el número: un solo aviso. */
    public function channelReconnecting(ChannelAccount $account): void
    {
        $this->channel($account, self::RECONNECTING);
    }

    /** El canal no envía por culpa de la cuenta (`ChannelHealth`): un aviso por problema. */
    public function channelProblem(ChannelAccount $account): void
    {
        $fault = (string) $account->problem;
        // Una cuenta que se cae y vuelve cada pocos minutos no llena el correo: el mismo problema, una vez por hora. Si se queda así, sale cuando
        // pasa la hora (`igr:connections:pending-alerts`, 0.87.0).
        if ($fault === '' || ! Cache::add(RedisKey::for($account->workspace_id, 'channel_alert:'.$account->id.':'.$fault), 1, now()->addHour())) {
            return;
        }
        $account->forceFill(['alert_state' => self::PROBLEM, 'alert_sent_at' => now()])->save();
        $this->notifyChannel($account, $account->isMailbox() ? self::MAIL_QUIET : self::PROBLEM, ChannelFault::message($account, $fault));
    }

    /** El canal volvió a enviar: se avisa solo si se había avisado del problema. */
    public function channelRecovered(ChannelAccount $account): void
    {
        if ($account->alert_state !== self::PROBLEM) {
            return;
        }
        $account->forceFill(['alert_state' => null, 'alert_sent_at' => null])->save();
        $this->notifyChannel($account, $account->isMailbox() ? self::MAIL_BACK : self::PROBLEM_OK, null);
    }

    /** Meta le prohibió algo a la cuenta de WhatsApp, o ya se lo devolvió (`$message` null). */
    public function channelRestricted(ChannelAccount $account, ?string $message): void
    {
        // Una infracción sola avisa y no prohíbe nada: a la agencia le llega si de verdad algo dejó de salir.
        $this->notifyChannel($account, $message !== null ? self::RESTRICTED : self::RESTRICTED_OK, $message, agency: $message === null || WhatsAppRestriction::active($account));
    }

    /** Queda poco saldo de SMS (0.80.0): un aviso, hasta que lo recarguen. */
    public function smsBalanceLow(ChannelAccount $account): void
    {
        $this->notifyChannel($account, self::LOW_BALANCE, SmsBalance::message($account));
    }

    /** Otro asistente se quedó con los chats del número, o ya vuelven a llegar aquí (0.87.0): lo decide `OtherAssistantSignals`. */
    public function channelOtherAssistant(ChannelAccount $account, string $state): void
    {
        $this->notifyChannel($account, $state, $state === self::OTHER_ASSISTANT ? OtherAssistant::message($account)
            : __('Ya llegan chats nuevos a tu bandeja. Los que tenía el otro asistente siguen con él hasta que pasen 24 horas sin que el cliente escriba.'));
    }

    private function notifyChannel(ChannelAccount $account, string $state, ?string $detail, bool $agency = true): void
    {
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace !== null) {
            $name = $account->identity ?? $account->display_name;
            // Con la hora: el mismo problema puede volver y es otro aviso. Una dirección que recibe se nombra sola: «correo ventas@…» es la que envía.
            $this->send($workspace, $state, $account->isMailbox() ? $name : $account->channel->label(), $name, null, $detail, $account->isMailbox() ? self::RECEIVING : 'conexiones',
                $account->publicId().':'.now()->getTimestamp(), $agency);
        }
    }

    /** La clave de IA del negocio dejó de servir (`code`, con el modelo que falló) o ya sirve otra vez (sin `code`). */
    public function aiKey(Workspace $workspace, AiProviderKey $key, ?string $code, string $model): void
    {
        // Con la hora: el mismo problema puede volver el mismo día y es otro aviso.
        $this->send($workspace, $code !== null ? self::AI_KEY : self::AI_KEY_OK, AiProviders::label($key->provider), null, null,
            $code !== null ? AiKeyMessages::for($key->provider, $code, $model) : null, 'ia', $key->publicId().':'.now()->getTimestamp());
    }

    /**
     * Los formularios de anuncios de una página o cuenta dejaron de traer leads (0.80.0): un aviso, como mucho uno por hora. El que se queda
     * por eso sin salir queda anotado y sale con la primera falla después de la hora, si sigue sin funcionar (0.87.0).
     */
    public function leadSource(LeadAdSource $source): void
    {
        $workspace = Workspace::query()->find($source->workspace_id);
        // Con la conexión caída ya salió su propio aviso («Vuelve a conectar…») o la desconectaron a propósito.
        if ($workspace === null || self::connectionDown($source)) {
            return;
        }
        if (! Cache::add(RedisKey::for($workspace->id, 'lead_source_alert:'.$source->id), 1, now()->addHour())) {
            Cache::put(self::heldKey($source), 1, now()->addDay());

            return;
        }
        Cache::forget(self::heldKey($source));
        $this->send($workspace, self::LEADS, self::adsPlatform($source), $source->name, null, $source->last_error, 'leads', $source->publicId().':'.now()->getTimestamp());
    }

    /** ¿Quedó un aviso de esta fuente sin salir? Cuando vuelve a funcionar ya no hace falta (`$working`). */
    public function leadSourceHeld(LeadAdSource $source, bool $working = false): bool
    {
        return $working ? Cache::forget(self::heldKey($source)) : Cache::has(self::heldKey($source));
    }

    /** Una hoja donde se guarda algo se detuvo y hace falta que alguien la arregle (0.90.0): `ExportAlerts` decide cuándo. A la agencia no se le cuenta: es la hoja del negocio. */
    public function sheet(SheetLink $link): void
    {
        $workspace = Workspace::query()->find($link->workspace_id);
        if ($workspace !== null) {
            $this->send($workspace, self::SHEET, SheetsConnection::LABEL, ExportNames::of(ExportScope::of($link, $workspace)), null, ExportProblems::of($link)['text'] ?? null,
                self::sheetPath($link), $link->publicId().':'.now()->getTimestamp(), agency: false);
        }
    }

    /** La tarjeta de Google Sheets en Conexiones, abierta en esa hoja. */
    private static function sheetPath(SheetLink $link): string
    {
        return 'conexiones?tarjeta=sheets&hoja='.$link->publicId();
    }

    private static function heldKey(LeadAdSource $source): string
    {
        return RedisKey::for($source->workspace_id, 'lead_source_alert_held:'.$source->id);
    }

    private static function connectionDown(LeadAdSource $source): bool
    {
        $connection = $source->oauth_connection_id !== null ? OAuthConnection::query()->find($source->oauth_connection_id) : null;

        return $connection !== null && ! $connection->isActive();
    }

    private static function adsPlatform(LeadAdSource $source): string
    {
        return $source->platform === LeadAdSource::LINKEDIN ? 'LinkedIn' : __('Facebook e Instagram');
    }

    private function channel(ChannelAccount $account, string $state): void
    {
        if ($account->alert_state === $state) {
            return;
        }
        $account->forceFill(['alert_state' => $state, 'alert_sent_at' => now()])->save();
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace !== null) {
            $this->send($workspace, $state, $account->channel->label(), $account->identity ?? $account->display_name, null, $account->last_error, 'conexiones', $account->publicId());
        }
    }

    /**
     * Lo que muestra el aviso del Inicio y de Conexiones, lo más urgente primero. Corre con el espacio de trabajo activo.
     *
     * @return list<array<string, mixed>>
     */
    public function problems(): array
    {
        $order = [self::EXPIRED => 0, self::DISCONNECTED => 1, self::PROBLEM => 1, self::MAIL_QUIET => 1, self::RESTRICTED => 1, self::AI_KEY => 1, self::LEADS => 1, self::OTHER_ASSISTANT => 1, self::SHEET => 1, self::RECONNECTING => 2, self::EXPIRES_1D => 3, self::LOW_BALANCE => 3, self::EXPIRES_7D => 4];
        $out = [];
        foreach (OAuthConnection::query()->whereIn('status', [OAuthConnection::ACTIVE, OAuthConnection::EXPIRED, OAuthConnection::ERROR])->orderBy('created_at')->get() as $c) {
            $state = self::stateOf($c);
            if ($state === null) {
                continue;
            }
            $out[] = [
                'kind' => 'connection',
                'id' => $c->publicId(),
                'provider' => $c->provider->value,
                'subject' => match (true) {
                    str_starts_with($c->subject, 'staff:') => 'calendar',
                    $c->provider === ConnectionProvider::MetaWhatsApp => 'whatsapp',
                    $c->subject === SheetsConnection::SUBJECT => 'sheets',
                    default => 'workspace',
                },
                'state' => $state,
                'name' => $c->account_name,
                'expires_at' => self::deadline($c)?->toIso8601String(),
                'message' => $state === self::EXPIRED ? $c->last_error : null,
            ];
        }
        $accounts = ChannelAccount::query()->whereIn('status', [self::DISCONNECTED, self::RECONNECTING])->whereColumn('alert_state', 'status')
            ->where('alert_sent_at', '>=', now()->subDays(self::CHANNEL_NOTICE_DAYS))->orderBy('alert_sent_at')->get();
        foreach ($accounts as $a) {
            // Ya se volvió a conectar el mismo número o página: el aviso sobra.
            if ($a->status === self::DISCONNECTED && $a->external_id !== null && ChannelAccount::query()->where('provider', $a->provider)->where('external_id', $a->external_id)->where('status', '!=', 'disconnected')->exists()) {
                continue;
            }
            $out[] = [
                'kind' => 'channel',
                'id' => $a->publicId(),
                'provider' => in_array($a->provider, ['meta_cloud'], true) ? 'meta_whatsapp' : 'meta',
                'subject' => $a->channel->value,
                'state' => $a->status,
                'name' => $a->identity ?? $a->display_name,
                'expires_at' => null,
                'message' => $a->last_error,
            ];
        }
        // Los que no envían por culpa de la cuenta y los que Meta restringió (0.77.0).
        $timezone = $this->current->has() ? (string) ($this->current->get()->timezone ?: 'America/Bogota') : 'America/Bogota';
        foreach (ChannelAccount::query()->where('status', '!=', 'disconnected')->where(fn ($q) => $q->whereNotNull('problem')->orWhereNotNull('restriction'))->orderBy('problem_since')->get() as $a) {
            $restricted = $a->problem === null;
            if ($restricted && ! WhatsAppRestriction::visible($a)) {
                continue;
            }
            $out[] = [
                'kind' => 'channel',
                'id' => $a->publicId(),
                'provider' => $a->provider === 'meta_cloud' ? 'meta_whatsapp' : (in_array($a->provider, ['meta_messenger', 'meta_instagram'], true) ? 'meta' : $a->provider),
                'subject' => $a->channel->value,
                'state' => $restricted ? self::RESTRICTED : ($a->isMailbox() ? self::MAIL_QUIET : self::PROBLEM),
                'name' => $a->identity ?? $a->display_name,
                'expires_at' => null,
                'message' => $restricted ? WhatsAppRestriction::message($a, $timezone) : ChannelFault::message($a, (string) $a->problem),
                'action' => $restricted ? 'check' : ChannelFault::action($a, (string) $a->problem),
            ];
        }
        // Los números que contesta otro asistente (0.87.0). Si solo se queda con unos chats, o el negocio pidió no avisar, lo dice la
        // tarjeta del número y no el Inicio.
        foreach (ChannelAccount::query()->where('status', '!=', 'disconnected')->whereNull('problem')->whereNotNull('other_assistant')->orderBy('created_at')->get() as $a) {
            $other = OtherAssistant::present($a);
            if ($other === null || $other['level'] !== OtherAssistant::ALL || $other['quiet']) {
                continue;
            }
            $out[] = [
                'kind' => 'channel',
                'id' => $a->publicId(),
                'provider' => 'meta_whatsapp',
                'subject' => $a->channel->value,
                'state' => self::OTHER_ASSISTANT,
                'name' => $a->identity ?? $a->display_name,
                'expires_at' => null,
                'message' => OtherAssistant::message($a),
                'action' => 'check',
            ];
        }
        foreach (AiProviderKey::query()->where('status', 'error')->whereNotNull('alert_state')->orderBy('provider')->get() as $key) {
            $problem = AiKeyStatus::problem($key->alert_state);
            $out[] = [
                'kind' => 'ai',
                'id' => $key->publicId(),
                'provider' => $key->provider,
                'subject' => 'ai',
                'state' => self::AI_KEY,
                'name' => AiProviders::label($key->provider),
                'expires_at' => null,
                'message' => $problem !== null ? AiKeyMessages::for($key->provider, $problem['code'], $problem['model']) : null,
            ];
        }
        foreach (LeadAdSource::query()->where('status', 'error')->orderBy('created_at')->get() as $source) {
            if (self::connectionDown($source)) {
                continue;
            }
            $out[] = [
                'kind' => 'leads',
                'id' => $source->publicId(),
                'provider' => $source->platform,
                'subject' => 'leads',
                'state' => self::LEADS,
                'name' => $source->name,
                'expires_at' => null,
                'message' => $source->last_error,
            ];
        }
        // Las hojas que se detuvieron (0.90.0). Sin permiso de Google ya lo dice la conexión, y lo de la plataforma no es del negocio.
        foreach (SheetLink::query()->where('use', 'export')->where('status', 'broken')->whereNotIn('problem', ['auth', 'setup'])->orderBy('problem_at')->limit(20)->get() as $link) {
            $out[] = [
                'kind' => 'sheet',
                'id' => $link->publicId(),
                'provider' => ConnectionProvider::Google->value,
                'subject' => SheetsConnection::SUBJECT,
                'state' => self::SHEET,
                'name' => $this->current->has() ? ExportNames::of(ExportScope::of($link, $this->current->get())) : $link->file_name,
                'expires_at' => null,
                'message' => ExportProblems::of($link)['text'] ?? null,
            ];
        }
        // El saldo vive cifrado en la configuración de la cuenta; casi siempre es una sola por negocio.
        foreach (ChannelAccount::query()->whereIn('provider', SmsBalance::PROVIDERS)->where('status', '!=', 'disconnected')->whereNull('problem')->orderBy('created_at')->get() as $a) {
            if (! (SmsBalance::present($a)['low'] ?? false)) {
                continue;
            }
            $out[] = [
                'kind' => 'channel',
                'id' => $a->publicId(),
                'provider' => $a->provider,
                'subject' => $a->channel->value,
                'state' => self::LOW_BALANCE,
                'name' => $a->identity ?? $a->display_name,
                'expires_at' => null,
                'message' => SmsBalance::message($a),
            ];
        }
        usort($out, fn (array $x, array $y): int => $order[$x['state']] <=> $order[$y['state']]);

        return $out;
    }

    /**
     * @param  string  $ref  el ID público de lo que avisa, con `:` y la hora si el mismo aviso puede repetirse
     * @param  bool  $agency  en false, es cosa del negocio y a su agencia no se le cuenta
     */
    private function send(Workspace $workspace, string $state, string $provider, ?string $account, ?CarbonImmutable $expiresAt, ?string $detail, string $path, string $ref, bool $agency = true): void
    {
        $brand = $this->branding->for($workspace);
        $timezone = (string) ($workspace->timezone ?: 'America/Bogota');
        $date = $expiresAt?->setTimezone($timezone)->settings(['locale' => 'es'])->isoFormat('D [de] MMMM');
        $route = ltrim((string) (config('igr-connections.return_paths.'.$path) ?? $path), '/');
        $url = rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId().'/'.$route;
        // También en el centro de avisos de la app de dueños y administradores (lote 0.4.0).
        $vars = ['provider' => $provider, 'account' => (string) $account, 'date' => (string) $date];
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'connection.alert',
            group: 'connections',
            title: match ($state) {
                self::EXPIRES_7D => __('La conexión con :provider vence el :date', $vars),
                self::EXPIRES_1D => __('La conexión con :provider vence mañana', $vars),
                self::DISCONNECTED => __('Tu :provider :account se desconectó', $vars),
                self::RECONNECTING => __('Tu :provider :account todavía no vuelve', $vars),
                self::PROBLEM => __('Tu :provider :account dejó de enviar', $vars),
                self::PROBLEM_OK => __('Tu :provider :account ya funciona otra vez', $vars),
                self::MAIL_QUIET => __('Dejaron de llegar los correos de :account', $vars),
                self::MAIL_BACK => __('Vuelven a llegar los correos de :account', $vars),
                self::RESTRICTED => __('Meta restringió tu :provider :account', $vars),
                self::RESTRICTED_OK => __('Meta quitó la restricción de tu :provider :account', $vars),
                self::AI_KEY => __('Tu clave de IA de :provider dejó de funcionar', $vars),
                self::AI_KEY_OK => __('Tu clave de IA de :provider ya funciona otra vez', $vars),
                self::LEADS => __('Dejaron de llegar los leads de tus anuncios de :provider (:account)', $vars),
                self::LOW_BALANCE => __('Te queda poco saldo de :provider', $vars),
                self::OTHER_ASSISTANT => __('Otro asistente está contestando en tu :provider :account', $vars),
                self::OTHER_ASSISTANT_OK => __('Los chats de tu :provider :account vuelven a llegar aquí', $vars),
                self::SHEET => __('«:account» dejó de guardarse en tu hoja de Google', $vars),
                default => __('Vuelve a conectar :provider', $vars),
            },
            body: $detail !== null ? mb_substr($detail, 0, 300) : null,
            path: $route,
            dedupe: 'connection:'.$ref.':'.$state,
        ));
        // A la gente de su agencia le llega junto con lo de sus otros clientes (0.87.0), no un correo por cada negocio.
        $grouped = $agency ? $this->agency->record($workspace, $state, explode(':', $ref)[0], $provider, $account, $detail, $route) : [];
        $recipients = $workspace->users()->wherePivotIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])->whereNotIn('users.id', $grouped)->pluck('email')
            ->map(fn ($e) => (string) $e)->filter(fn (string $e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false)->unique()->take(10);
        foreach ($recipients as $to) {
            try {
                Mail::to($to)->send(new ConnectionAlertMail($workspace->name, $state, $provider, $account, $date, $detail !== null ? mb_substr($detail, 0, 300) : null, $brand, $url));
            } catch (Throwable $e) {
                Log::warning('igr.connections.alert_failed', ['workspace' => $workspace->id, 'ref' => $ref, 'state' => $state, 'error' => class_basename($e)]);
            }
        }
        Log::info('igr.connections.alert', ['workspace' => $workspace->id, 'ref' => $ref, 'state' => $state, 'recipients' => $recipients->count(), 'agency' => count($grouped)]);
    }
}
