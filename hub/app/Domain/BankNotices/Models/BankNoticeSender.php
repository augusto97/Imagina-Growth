<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un banco que le avisa los pagos a un negocio (0.96.0, docs/diseno/correo-que-entra.md §5). Lo identifica **el dominio que firma sus correos**,
 * no el nombre del remitente: ese lo puede escribir cualquiera. Un banco que firma con dos dominios son dos.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $domain
 * @property string $name como lo llama el negocio
 * @property list<string>|null $recipients a qué correos del negocio le escribe; null si el banco no firma a quién va dirigido
 * @property bool $auto_confirm
 * @property string|null $auto_cap
 * @property string|null $auto_by
 * @property CarbonInterface|null $auto_at
 * @property string|null $auto_off_reason
 * @property CarbonInterface|null $auto_off_at
 * @property CarbonInterface|null $asked_at
 * @property CarbonInterface|null $streak_from desde cuándo se cuentan los confirmados bien (`AutoConfirm`)
 * @property CarbonInterface|null $created_at
 */
class BankNoticeSender extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'bns';

    protected $fillable = ['workspace_id', 'domain', 'name', 'recipients', 'auto_confirm', 'auto_cap', 'auto_by', 'auto_at', 'auto_off_reason', 'auto_off_at', 'asked_at', 'streak_from'];

    protected $attributes = ['auto_confirm' => false];

    protected function casts(): array
    {
        return ['recipients' => 'encrypted:array', 'auto_confirm' => 'boolean', 'auto_cap' => 'decimal:2', 'auto_at' => 'datetime', 'auto_off_at' => 'datetime', 'asked_at' => 'datetime', 'streak_from' => 'datetime'];
    }

    /** @return HasMany<BankNoticePattern, $this> */
    public function patterns(): HasMany
    {
        return $this->hasMany(BankNoticePattern::class, 'sender_id');
    }
}
