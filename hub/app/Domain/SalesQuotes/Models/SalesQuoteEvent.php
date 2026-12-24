<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Algo que pasó con una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.3). Solo se agregan, y solo las agrega `QuoteDesk`: nada
 * las cambia (salvo al borrar a la persona, `DeleteContactData`). El orden es el de `id`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $quote_id
 * @property string $kind
 * @property int $version la que estaba en ese momento
 * @property string|null $user_id quien lo hizo; null: el cliente o el sistema
 * @property array<string, mixed>|null $data sin datos personales
 * @property array<string, mixed>|null $snapshot cifrada: lo que veía el cliente en esa versión (`QuoteContent`)
 * @property CarbonInterface|null $created_at
 */
class SalesQuoteEvent extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'sqe';

    /** `asked`: el cliente tocó «Tengo una pregunta» o «Pedir que la actualicen». */
    public const KINDS = ['created', 'sent', 'changed', 'viewed', 'accepted', 'declined', 'expired', 'renewed', 'cancelled', 'reminded', 'asked'];

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'quote_id', 'kind', 'version', 'user_id', 'data', 'snapshot'];

    protected $hidden = ['snapshot'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('sales_quote_events is append only'));
    }

    protected function casts(): array
    {
        return ['version' => 'integer', 'data' => 'array', 'snapshot' => 'encrypted:array', 'created_at' => 'datetime'];
    }
}
