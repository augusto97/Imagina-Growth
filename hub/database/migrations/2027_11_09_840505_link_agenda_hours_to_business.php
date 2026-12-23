<?php

declare(strict_types=1);

use App\Domain\Workspaces\Support\BusinessHours;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un solo horario del negocio (0.84.0, U5): la agenda sigue el de Tu negocio, salvo que tenga otro para las citas.
 * `dates_only`: esa fila solo trae las fechas especiales; la semana es la de Tu negocio.
 *
 * Aquí se marca así la agenda que ya tenía el mismo horario (nada cambia ese día; desde ahora lo sigue). La que tenía otro,
 * o un negocio que en Tu negocio abre en festivos (la agenda los cierra), se queda con el suyo. Las filas no se borran: si
 * hay que volver a la versión anterior, la agenda encuentra su semana.
 */
return new class extends Migration
{
    private const CHUNK = 200;

    public function up(): void
    {
        if (! Schema::hasColumn('booking_availability', 'dates_only')) {
            Schema::table('booking_availability', function (Blueprint $table): void {
                $table->boolean('dates_only')->default(false)->after('exceptions');
            });
        }
        DB::table('workspaces')->whereIn('id', DB::table('booking_availability')->whereNull('staff_id')->select('workspace_id'))
            ->select(['id', 'settings'])->chunkById(self::CHUNK, function ($workspaces): void {
                $rows = DB::table('booking_availability')->whereIn('workspace_id', $workspaces->pluck('id'))->whereNull('staff_id')
                    ->get(['workspace_id', 'weekday', 'start_time', 'end_time'])->groupBy('workspace_id');
                $same = [];
                foreach ($workspaces as $workspace) {
                    $general = json_decode((string) $workspace->settings, true)['business_hours'] ?? null;
                    if (is_array($general) && self::matches(BusinessHours::normalize($general), $rows[$workspace->id]->all())) {
                        $same[] = $workspace->id;
                    }
                }
                if ($same !== []) {
                    DB::table('booking_availability')->whereIn('workspace_id', $same)->whereNull('staff_id')->update(['dates_only' => true]);
                }
            });
    }

    /**
     * @param  array<string, string|bool|null>  $general
     * @param  list<stdClass>  $rows
     */
    private static function matches(array $general, array $rows): bool
    {
        $agenda = [];
        foreach ($rows as $row) {
            $agenda[(int) $row->weekday][] = substr((string) $row->start_time, 0, 5).'-'.substr((string) $row->end_time, 0, 5);
        }
        foreach (BusinessHours::DAYS as $day => $key) {
            if (($agenda[$day] ?? []) !== ($general[$key] === null ? [] : [$general[$key]])) {
                return false;
            }
        }

        return $general['closed_holidays'] === true;
    }

    public function down(): void
    {
        Schema::table('booking_availability', fn (Blueprint $table) => $table->dropColumn('dates_only'));
    }
};
