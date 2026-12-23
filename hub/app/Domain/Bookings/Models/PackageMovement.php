<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Una línea del libro de sesiones de un paquete comprado (0.83.0, docs/diseno/paquetes-sesiones.md §6.1). Solo se agregan, y solo las
 * agrega `PackageLedger`: nada las cambia ni las borra (salvo al borrar a la persona, `DeleteContactData`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $purchase_id
 * @property string $kind purchase | use | return | adjust | expire | refund
 * @property int $amount con signo: usar una es -1
 * @property string|null $appointment_id
 * @property string|null $user_id quien lo hizo; null: el cliente o el sistema
 * @property string|null $reason cifrado: lo escribe el equipo
 * @property CarbonInterface|null $created_at
 */
class PackageMovement extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'pkm';

    public const KINDS = ['purchase', 'use', 'return', 'adjust', 'expire', 'refund'];

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'purchase_id', 'kind', 'amount', 'appointment_id', 'user_id', 'reason'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('package_movements is append only'));
    }

    protected function casts(): array
    {
        return ['amount' => 'integer', 'reason' => 'encrypted', 'created_at' => 'datetime'];
    }
}
