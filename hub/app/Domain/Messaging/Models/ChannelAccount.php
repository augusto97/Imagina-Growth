<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Connections\Support\UsesOAuthConnection;
use App\Domain\Messaging\Enums\Channel;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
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
 * @property string|null $alert_state último estado avisado por correo (expires_7d, expires_1d, expired, disconnected)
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
     * Las cuentas que no quitó una persona: las activas, en pausa o con error, y las desconectadas que se cayeron solas.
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

    public function isActive(): bool
    {
        return $this->status === 'active';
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

    /** La cuenta por defecto y activa del canal en el espacio de trabajo actual. */
    public static function defaultFor(Channel $channel): ?self
    {
        return self::query()->where('channel', $channel->value)->where('status', 'active')
            ->orderByDesc('is_default')->orderBy('created_at')->first();
    }
}
