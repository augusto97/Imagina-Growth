<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Supresión por canal e índice ciego del correo o teléfono (modelo-de-datos.md
 * §3): rebote, queja, baja, registro de exclusión (RNE, REPEP), manual o
 * bloqueo de WhatsApp. SendPolicy la consulta antes de cada envío.
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $channel
 * @property string $value_bidx
 * @property string $reason
 * @property CarbonInterface|null $created_at
 */
class Suppression extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    public const REASONS = ['bounce', 'complaint', 'unsubscribe', 'rne', 'repep', 'manual', 'wa_block', self::ERASED];

    /** Pidió borrar sus datos (0.78.0): no se le vuelve a hacer marketing, pero si escribe o compra, sí se le responde y se le avisa. */
    public const ERASED = 'erased';

    /** Bloquean todo, también lo transaccional. */
    public const HARD = ['bounce', 'complaint', 'wa_block', 'manual'];

    protected $fillable = ['workspace_id', 'channel', 'value_bidx', 'reason'];

    /**
     * Agrega la supresión si no existe (una por canal y valor; gana la primera razón). Una que bloquea todo le gana a la de
     * quien borró sus datos: si su correo rebota o el equipo lo bloquea, ya no se le escribe nada.
     */
    public static function add(string $workspaceId, string $channel, string $bidx, string $reason): bool
    {
        $added = self::query()->insertOrIgnore([
            'workspace_id' => $workspaceId, 'channel' => $channel, 'value_bidx' => $bidx, 'reason' => $reason, 'created_at' => now(),
        ]) > 0;
        if (! $added && in_array($reason, self::HARD, true)) {
            // Desde la 0.96.0 un rebote se perdona si la persona vuelve a escribir (`SendPolicy`): una queja o un bloqueo le ganan, y otro rebote
            // cuenta desde ahora.
            return DB::table('suppressions')->where('workspace_id', $workspaceId)->where('channel', $channel)->where('value_bidx', $bidx)
                ->whereIn('reason', [self::ERASED, 'bounce'])->update(['reason' => $reason, 'created_at' => now()]) > 0;
        }

        return $added;
    }
}
