<?php

declare(strict_types=1);

namespace App\Domain\Agency\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * La revisión de la agencia del reporte mensual de un cliente (0.29.0, A5): su nota para ese mes (cifrada, va en el
 * PDF y se puede cambiar hasta que se envía) y el estado del envío en lote («Enviar a todos»). Una por cliente y mes;
 * puede existir antes que el reporte.
 *
 * @property string $id
 * @property string $workspace_id
 * @property Carbon $period
 * @property string|null $note
 * @property string|null $note_by
 * @property Carbon|null $note_at
 * @property string|null $send_status queued | failed
 * @property Carbon|null $send_queued_at
 * @property string|null $send_queued_by
 * @property string|null $send_error
 */
class MonthlyReportReview extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'mrv';

    /** Largo máximo de la nota de la agencia. */
    public const NOTE_MAX = 1500;

    protected $fillable = ['workspace_id', 'period', 'note', 'note_by', 'note_at', 'send_status', 'send_queued_at', 'send_queued_by', 'send_error'];

    protected function casts(): array
    {
        return ['period' => 'date', 'note' => 'encrypted', 'note_at' => 'datetime', 'send_queued_at' => 'datetime'];
    }
}
