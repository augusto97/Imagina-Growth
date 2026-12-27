<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Models;

use App\Domain\BankNotices\Reading\NoticeReader;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Cómo se lee un tipo de aviso de un banco, o cuál no es de plata que entra (0.96.0, `Reading\NoticeReader`).
 *
 * @phpstan-import-type Way from NoticeReader
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $sender_id
 * @property string $kind
 * @property list<Way> $ways
 * @property array{thousands: string|null, decimal: string|null}|null $style
 * @property int $times_read
 * @property CarbonInterface|null $last_read_at
 * @property string|null $taught_by
 * @property CarbonInterface|null $created_at
 */
class BankNoticePattern extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'bnp';

    /** Entró plata. */
    public const INCOME = 'income';

    /** Una compra con la tarjeta, un extracto, publicidad: no se guarda nada. */
    public const IGNORE = 'ignore';

    protected $fillable = ['workspace_id', 'sender_id', 'kind', 'ways', 'style', 'times_read', 'last_read_at', 'taught_by'];

    protected $hidden = ['ways'];

    protected function casts(): array
    {
        return ['ways' => 'encrypted:array', 'style' => 'array', 'times_read' => 'integer', 'last_read_at' => 'datetime'];
    }
}
