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
 * @property string|null $alert_state último estado avisado por correo (expires_7d, expires_1d, expired, disconnected, reconnecting)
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

    /** WhatsApp no oficial (WhatsApp Web): sin marketing, con topes fijos de la plataforma (cumplimiento.md §5.2). */
    public const UNOFFICIAL = [self::ZENDER, self::IMAGINA_WHATS];

    /**
     * Meta desconectó el número al cambiar de celular o reinstalar WhatsApp Business y lo está volviendo a conectar
     * (0.75.0, `Actions\ReconnectWhatsAppFromMeta`): se sigue recibiendo, los envíos esperan y vuelve solo.
     */
    public const RECONNECTING = 'reconnecting';

    /** Con el canal puesto: envía ahora o vuelve solo en minutos. Lo que decide qué se ofrece y por dónde sale. */
    public const CONNECTED = ['active', self::RECONNECTING];

    protected $fillable = ['workspace_id', 'channel', 'provider', 'display_name', 'config', 'oauth_connection_id', 'identity', 'external_id', 'quality_rating', 'messaging_limit_tier', 'warmup_started_at', 'is_default', 'status', 'last_error', 'alert_state', 'alert_sent_at', 'risk_accepted_at', 'risk_accepted_by'];

    protected $hidden = ['config'];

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
        });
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
     * La cuenta por defecto del canal en el espacio de trabajo actual: activa o reconectando (lo automático espera a que
     * vuelva el número principal en lugar de salir por otro, 0.75.0).
     */
    public static function defaultFor(Channel $channel): ?self
    {
        return self::query()->where('channel', $channel->value)->whereIn('status', self::CONNECTED)
            ->orderByDesc('is_default')->orderBy('created_at')->get()->first(fn (self $a): bool => $a->acceptsSends());
    }
}
