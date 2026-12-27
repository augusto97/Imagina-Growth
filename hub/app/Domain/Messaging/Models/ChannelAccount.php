<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Connections\Support\UsesOAuthConnection;
use App\Domain\Messaging\Enums\Channel;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Cuenta de un canal (modelo-de-datos.md §5): un dominio de correo, un número de
 * WhatsApp o una cuenta de SMS. `config` va cifrado (tokens, waba_id,
 * phone_number_id, DKIM). La gestiona M07.
 *
 * WhatsApp por Embedded Signup guarda el token del negocio en la conexión
 * (`oauth_connection_id`, §16): `credential('access_token')` lo toma de ahí y
 * cae al token pegado a mano si la cuenta se conectó a mano.
 *
 * @property string $id
 * @property string $workspace_id
 * @property Channel $channel
 * @property string $provider
 * @property string $display_name
 * @property array<string, mixed>|null $config
 * @property string|null $oauth_connection_id
 * @property string|null $identity
 * @property string|null $external_id
 * @property CarbonInterface|null $warmup_started_at
 * @property string|null $quality_rating
 * @property string|null $messaging_limit_tier
 * @property bool $is_default
 * @property string $status
 * @property string|null $last_error
 * @property int $send_failures envíos seguidos que fallaron por la cuenta (0.77.0, `ChannelHealth`)
 * @property string|null $problem qué le pasa a la cuenta (`ChannelFault`); null = funciona
 * @property CarbonInterface|null $problem_since
 * @property array<string, mixed>|null $restriction lo que Meta le prohibió y hasta cuándo (`WhatsAppRestriction`)
 * @property array<string, mixed>|null $other_assistant otro asistente contesta este número en Meta (0.87.0, `OtherAssistant`)
 * @property CarbonInterface|null $inbound_synced_at hasta cuándo se revisaron los entrantes en Imagina Whats
 * @property string|null $alert_state último estado avisado por correo (expires_7d, expires_1d, expired, disconnected, reconnecting, problem)
 * @property CarbonInterface|null $alert_sent_at
 * @property CarbonInterface|null $risk_accepted_at
 * @property string|null $risk_accepted_by
 * @property CarbonInterface|null $removed_at
 */
class ChannelAccount extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid, UsesOAuthConnection;

    public const ID_PREFIX = 'cha';

    public const ZENDER = 'zender';

    public const IMAGINA_WHATS = 'imagina_whats';

    /**
     * Una dirección que recibe correos (0.96.0, `Email\Mailbox\Mailboxes`): tiene chats, pero no envía nada. Lo que se responde en ellos
     * sale por el correo del negocio (`Email\Mailbox\MailReply`).
     */
    public const MAILBOX = 'mailbox';

    /** WhatsApp no oficial (WhatsApp Web): sin marketing, con topes fijos de la plataforma (cumplimiento.md §5.2). */
    public const UNOFFICIAL = [self::ZENDER, self::IMAGINA_WHATS];

    /**
     * Meta desconectó el número al cambiar de celular o reinstalar WhatsApp Business y lo está volviendo a conectar
     * (0.75.0, `Actions\ReconnectWhatsAppFromMeta`): se sigue recibiendo, los envíos esperan y vuelve solo.
     */
    public const RECONNECTING = 'reconnecting';

    /** Con el canal puesto: envía ahora o vuelve solo en minutos. Lo que decide qué se ofrece y por dónde sale. */
    public const CONNECTED = ['active', self::RECONNECTING];

    /**
     * Lo que es de la conexión con Meta: lo único que cambia al volver a conectar (`reconnectedWith`, 0.77.0). Lo demás de
     * `config` son ajustes del negocio (llamadas, respuestas a comentarios…) y se queda.
     */
    private const CONNECTION_KEYS = ['access_token', 'page_access_token', 'waba_id', 'phone_number_id', 'page_id', 'ig_user_id', 'connected_via',
        'coexistence', 'already_on_api', 'reconnect', 'comments'];

    /**
     * Lo que queda guardado de una cuenta desconectada para cuando vuelva (0.77.0): los identificadores, los ajustes y el PIN
     * que Meta pide para volver a registrar el número. Nunca un token ni una clave: una clave nueva de `config` que no esté
     * aquí se borra al desconectar.
     */
    private const KEPT_KEYS = ['domain', 'from_email', 'waba_id', 'phone_number_id', 'page_id', 'ig_user_id', 'two_step_pin', 'capi_dataset_id',
        'calling', 'comment_replies', 'comment_ai'];

    protected $fillable = ['workspace_id', 'channel', 'provider', 'display_name', 'config', 'oauth_connection_id', 'identity', 'external_id', 'quality_rating', 'messaging_limit_tier', 'warmup_started_at', 'is_default', 'status', 'last_error', 'alert_state', 'alert_sent_at', 'risk_accepted_at', 'risk_accepted_by'];

    protected $hidden = ['config'];

    protected $attributes = ['send_failures' => 0];

    /** Los datos con los que se envía: si cambian, las fallas de antes ya no cuentan (0.77.0). */
    private const SECRETS = ['access_token', 'page_access_token', 'phone_number_id', 'api_key', 'api_secret', 'host', 'port', 'encryption', 'username', 'password',
        'account_sid', 'auth_token', 'application_id', 'application_token', 'base_url', 'account_id', 'wa_account_id', 'from'];

    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
            'config' => 'encrypted:array',
            'is_default' => 'boolean',
            'risk_accepted_at' => 'datetime',
            'warmup_started_at' => 'datetime',
            'alert_sent_at' => 'datetime',
            'removed_at' => 'datetime',
            'send_failures' => 'integer',
            'problem_since' => 'datetime',
            'restriction' => 'array',
            'other_assistant' => 'array',
            'inbound_synced_at' => 'datetime',
        ];
    }

    /**
     * `removed_at` (0.71.1) dice que una persona quitó el canal en Conexiones: solo vale mientras sigue desconectado. Al
     * volver a conectarlo (o con cualquier otro estado) se borra, así una caída de después sí se avisa.
     */
    protected static function booted(): void
    {
        static::saving(function (self $account): void {
            if ($account->status !== 'disconnected' && $account->removed_at !== null) {
                $account->removed_at = null;
            }
            if ($account->exists && $account->startsClean()) {
                $account->send_failures = 0;
                $account->problem = null;
                $account->problem_since = null;
            }
            // Otra conexión, u otra vez conectado (0.87.0): quién contesta el número se vuelve a mirar desde cero.
            if ($account->exists && $account->other_assistant !== null && $account->isAnotherConnection()) {
                $account->other_assistant = null;
            }
        });
    }

    /** ¿Lo que se está guardando la desconecta, la vuelve a conectar o la pasa a otra conexión? */
    private function isAnotherConnection(): bool
    {
        return $this->isDirty('oauth_connection_id') || ($this->isDirty('status') && in_array('disconnected', [$this->status, $this->getOriginal('status')], true));
    }

    /**
     * ¿Es otra vez una cuenta sin fallas? (0.77.0) Al desconectarla o reconectarla y al cambiar la clave con la que envía. El
     * aviso de que ya funciona sale con el primer envío bueno (`ChannelHealth::worked`).
     */
    private function startsClean(): bool
    {
        if ($this->problem === null && $this->send_failures === 0) {
            return false;
        }
        if ($this->isAnotherConnection()) {
            return true;
        }
        $only = array_flip(self::SECRETS);

        return $this->isDirty('config') && array_intersect_key($this->config ?? [], $only) != array_intersect_key((array) ($this->getOriginal('config') ?? []), $only);
    }

    /**
     * Las cuentas que no quitó una persona: las activas, en pausa, reconectando o con error, y las desconectadas que se cayeron solas.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeNotRemoved(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->where($query->qualifyColumn('status'), '!=', 'disconnected')->orWhereNull($query->qualifyColumn('removed_at')));
    }

    /**
     * Las que tienen chats en la bandeja (0.96.0, `holdsChats`): las de los canales que conversan y, de correo, solo las que reciben.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeHoldsChats(Builder $query): Builder
    {
        $chats = array_filter(Channel::cases(), fn (Channel $c): bool => $c->isConversational() && $c !== Channel::Email);

        return $query->where(fn ($q) => $q->whereIn($query->qualifyColumn('channel'), array_column($chats, 'value'))
            ->orWhere($query->qualifyColumn('provider'), self::MAILBOX));
    }

    /**
     * Las que envían (0.96.0). Quien busca por dónde mandar un correo la usa siempre: una dirección que solo recibe también es una cuenta
     * de correo activa.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSends(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('provider'), '!=', self::MAILBOX);
    }

    /** ¿Solo recibe correos? */
    public function isMailbox(): bool
    {
        return $this->provider === self::MAILBOX;
    }

    /**
     * ¿Sus mensajes son chats de la bandeja? **La** regla desde que el correo conversa (0.96.0): el canal solo no alcanza para saberlo. La
     * cuenta con la que se mandan las campañas es del mismo canal y no tiene ninguno, y la de la plataforma ni siquiera está guardada.
     */
    public function holdsChats(): bool
    {
        return $this->channel->isConversational() && ($this->channel !== Channel::Email || $this->isMailbox());
    }

    /** Un dato de la configuración cifrada (token, waba_id, dominio…). */
    public function credential(string $key): ?string
    {
        if ($key === 'access_token' && $this->provider === 'meta_cloud' && ($token = $this->connectionToken()) !== null) {
            return $token;
        }
        $value = $this->config[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /** @param array<string, mixed> $values */
    public function mergeConfig(array $values): void
    {
        $this->config = array_replace($this->config ?? [], $values);
    }

    /** @return array<string, mixed> `config` de una cuenta que se desconecta (`KEPT_KEYS`) */
    public function configToKeep(): array
    {
        return array_intersect_key($this->config ?? [], array_flip(self::KEPT_KEYS));
    }

    /**
     * La configuración al volver a conectar esta misma cuenta (0.77.0): los identificadores y el token nuevos sobre los
     * ajustes de antes.
     *
     * @param  array<string, mixed>  $fresh
     * @return array<string, mixed>
     */
    public function reconnectedWith(array $fresh): array
    {
        $before = $this->config ?? [];
        $kept = array_diff_key($before, array_flip(self::CONNECTION_KEYS));
        $otherId = ($before['phone_number_id'] ?? null) !== ($fresh['phone_number_id'] ?? null);
        if ($otherId || $this->status === 'disconnected') {
            // Meta da la copia de los contactos y del historial una vez por conexión: con la nueva se vuelve a pedir, y así
            // entra lo que se habló mientras estuvo desconectada (los mensajes que ya están no se repiten).
            $kept = array_diff_key($kept, array_flip(['synced', 'sync_requests', 'history', 'contacts']));
        }
        // Las llamadas se encienden en Meta por número, y el conjunto de datos es de la cuenta de WhatsApp.
        if ($otherId) {
            unset($kept['calling']);
        }
        if (($before['waba_id'] ?? null) !== ($fresh['waba_id'] ?? null)) {
            unset($kept['capi_dataset_id']);
        }

        return $fresh + $kept;
    }

    /**
     * La cuenta que ya tuvo ese número o esa página en el espacio de trabajo activo, también si se desconectó (0.77.0): al
     * volver a conectarla se usa la misma, con su historial, sus reglas y sus ajustes. Antes se creaba otra y el historial
     * quedaba partido. `$number`: el mismo teléfono puede volver con otro ID si quedó en otra cuenta de WhatsApp.
     */
    public static function previous(string $provider, string $externalId, ?string $number = null): ?self
    {
        $query = fn () => self::query()->where('provider', $provider)->orderByRaw("status = 'disconnected'")->orderByDesc('created_at')->orderByDesc('id');
        $same = $query()->where('external_id', $externalId)->first();
        if ($same !== null || self::digits($number) === null) {
            return $same;
        }

        return $query()->get()->first(fn (self $a): bool => self::digits($a->identity) === self::digits($number));
    }

    /**
     * **La** cuenta a la que va un aviso del proveedor con ese ID (el número, la página o la cuenta de Instagram). El mismo ID
     * puede quedar en una cuenta desconectada y en la activa (p. ej. se volvió a conectar en otro espacio de trabajo): gana la
     * activa; después la que está en pausa o reconectando, que también recibe (0.75.0).
     *
     * @param  list<string>  $providers
     */
    public static function forWebhook(array $providers, string $externalId): ?self
    {
        return self::withoutWorkspaceScope()->whereIn('provider', $providers)->where('external_id', $externalId)
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'disconnected' THEN 2 ELSE 1 END")->orderBy('id')->first();
    }

    /** Un teléfono con indicativo, solo sus números; null si no lo es (una página, un número de prueba corto). */
    public static function digits(?string $number): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $number) ?? '';

        return strlen($digits) >= 10 ? $digits : null;
    }

    /** La conexión se hizo pegando un token de Meta: ese token se cambia en la tarjeta (0.77.0), no volviendo a conectar. */
    public function usesPastedToken(): bool
    {
        return in_array($this->provider, ['meta_cloud', 'meta_messenger', 'meta_instagram'], true)
            && $this->oauth_connection_id === null && $this->status !== 'disconnected';
    }

    /** Lo que dijo Meta y qué hacer (0.77.0): con un token pegado se cambia en la tarjeta; con un clic se vuelve a conectar. */
    public function withAdvice(string $problem): string
    {
        return mb_substr(rtrim($problem, '. ').'. '.match (true) {
            $this->usesPastedToken() => __('Si sigue igual, toca «Cambiar token» y pega uno nuevo.'),
            $this->provider === 'meta_cloud' => __('Si sigue igual, vuelve a conectar WhatsApp en Conexiones.'),
            default => __('Si sigue igual, vuelve a conectar Meta en Conexiones y deja marcada esta página.'),
        }, 0, 500);
    }

    /** Envía ahora (y la IA responde). Para saber si el canal está puesto, `isConnected`; si recibe, `receives`. */
    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isReconnecting(): bool
    {
        return $this->status === self::RECONNECTING;
    }

    /** Activo o volviendo solo (`CONNECTED`): no se ofrece conectarlo otra vez ni se busca otro número. */
    public function isConnected(): bool
    {
        return in_array($this->status, self::CONNECTED, true);
    }

    /**
     * ¿Se le pueden dejar envíos? Activo, o reconectando desde hace menos de `meta.reconnect.hold_hours`: quedan aplazados
     * y salen solos cuando vuelva (`SendMessageJob`).
     */
    public function acceptsSends(): bool
    {
        if ($this->isActive() || ! $this->isReconnecting()) {
            return $this->isActive();
        }
        $since = $this->reconnectingSince();

        return $since === null || $since->greaterThan(CarbonImmutable::now()->subHours((int) config('igr-messaging.meta.reconnect.hold_hours', 24)));
    }

    /**
     * ¿Se cayó solo? (0.77.0) Desconectado por el proveedor o con error. Lo que una persona quitó o puso en pausa no: lo que iba
     * a salir por ahí no espera a que vuelva. Un número que Meta reconecta ya tuvo su día de espera (`acceptsSends`).
     */
    public function isDown(): bool
    {
        return ($this->status === 'disconnected' && $this->removed_at === null) || $this->status === 'error';
    }

    /** Desde cuándo espera a que Meta lo reconecte (también un número en pausa, que no cambia de estado), o null. */
    public function reconnectingSince(): ?CarbonImmutable
    {
        $since = ($this->config['reconnect'] ?? null)['since'] ?? null;

        return is_int($since) ? CarbonImmutable::createFromTimestamp($since) : null;
    }

    /**
     * Lo que llega se guarda siempre (0.75.0): también en pausa, con error o reconectando, donde solo se frenan los
     * envíos y la IA. Un canal desconectado no recibe.
     */
    public function receives(): bool
    {
        return $this->status !== 'disconnected';
    }

    /** Zender o Imagina Whats: conexión por WhatsApp Web, que WhatsApp puede bloquear. */
    public function isUnofficial(): bool
    {
        return in_array($this->provider, self::UNOFFICIAL, true);
    }

    /**
     * Topes fijos por hora y por día de una conexión no oficial, o null.
     *
     * @return array{hourly: int, daily: int}|null
     */
    public function unofficialCaps(): ?array
    {
        return $this->isUnofficial()
            ? ['hourly' => (int) config("igr-messaging.{$this->provider}.hourly_cap"), 'daily' => (int) config("igr-messaging.{$this->provider}.daily_cap")]
            : null;
    }

    /**
     * La cuenta por defecto del canal en el espacio de trabajo actual, para enviar: activa o reconectando (lo automático espera a que
     * vuelva el número principal en lugar de salir por otro, 0.75.0).
     */
    public static function defaultFor(Channel $channel): ?self
    {
        return self::query()->sends()->where('channel', $channel->value)->whereIn('status', self::CONNECTED)
            ->orderByDesc('is_default')->orderBy('created_at')->get()->first(fn (self $a): bool => $a->acceptsSends());
    }
}
