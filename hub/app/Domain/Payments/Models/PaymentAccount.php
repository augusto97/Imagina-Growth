<?php

declare(strict_types=1);

namespace App\Domain\Payments\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * La cuenta de una pasarela de pago del negocio (0.51.0): Mercado Pago o Wompi, una por pasarela. `config` va cifrado
 * (Mercado Pago: `access_token` y, si la pegó, `webhook_secret`; Wompi: `public_key`, `private_key` y `events_secret`) y
 * nunca sale en la API.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $provider mercadopago | wompi
 * @property string|null $name
 * @property string $mode production | test
 * @property array<string, mixed> $config
 * @property string|null $external_id
 * @property string $currency
 * @property string|null $country
 * @property bool $is_default
 * @property string $status active | error
 * @property string|null $last_error
 * @property CarbonInterface|null $last_event_at
 * @property string|null $created_by
 * @property CarbonInterface|null $created_at
 */
class PaymentAccount extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'pya';

    public const MERCADO_PAGO = 'mercadopago';

    public const WOMPI = 'wompi';

    public const PROVIDERS = [self::MERCADO_PAGO, self::WOMPI];

    protected $fillable = ['workspace_id', 'provider', 'name', 'mode', 'config', 'external_id', 'currency', 'country', 'is_default', 'status', 'last_error', 'last_event_at', 'created_by'];

    protected $hidden = ['config'];

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array',
            'is_default' => 'boolean',
            'last_event_at' => 'datetime',
        ];
    }

    /** Un dato de la configuración cifrada (llave, secreto…) o null. */
    public function credential(string $key): ?string
    {
        $value = $this->config[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** La cuenta con la que se cobra: la marcada por defecto o la primera activa. */
    public static function preferred(): ?self
    {
        return self::query()->where('status', 'active')->orderByDesc('is_default')->orderBy('created_at')->first();
    }
}
