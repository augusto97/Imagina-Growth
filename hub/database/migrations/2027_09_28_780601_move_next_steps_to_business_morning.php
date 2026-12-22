<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El próximo paso de un lead se guardaba a medianoche en UTC, que en América es la tarde del día anterior: la tarjeta
 * decía un día menos y salía antes en «Hoy» (0.78.0, `NextStep`). Los que ya estaban pasan a las 9 a. m. de ese mismo
 * día en la zona del negocio, y con ellos lo que el vendedor marcó hecho o pospuso (la marca lleva el momento).
 */
return new class extends Migration
{
    private const CHUNK = 500;

    public function up(): void
    {
        $this->move(fn (CarbonImmutable $at, string $tz) => $at->format('H:i:s') === '00:00:00'
            ? CarbonImmutable::parse($at->toDateString(), $tz)->setTime(9, 0)->utc() : null);
    }

    public function down(): void
    {
        $this->move(function (CarbonImmutable $at, string $tz): ?CarbonImmutable {
            $local = $at->setTimezone($tz);

            return $local->format('H:i:s') === '09:00:00' ? CarbonImmutable::parse($local->toDateString(), 'UTC') : null;
        });
    }

    /**
     * Por espacio de trabajo y por partes: una tabla grande no queda bloqueada.
     *
     * @param  Closure(CarbonImmutable, string): (CarbonImmutable|null)  $target
     */
    private function move(Closure $target): void
    {
        foreach (DB::table('workspaces')->orderBy('id')->get(['id', 'timezone']) as $workspace) {
            $tz = $workspace->timezone ?: 'America/Bogota';
            DB::table('leads')->where('workspace_id', $workspace->id)->whereNotNull('next_step_at')->select(['id', 'next_step_at'])
                ->chunkById(self::CHUNK, function ($leads) use ($workspace, $tz, $target): void {
                    foreach ($leads as $lead) {
                        $from = CarbonImmutable::parse((string) $lead->next_step_at, 'UTC');
                        $to = $target($from, $tz);
                        if ($to === null || $to->equalTo($from)) {
                            continue;
                        }
                        DB::table('leads')->where('id', $lead->id)->update(['next_step_at' => $to->toDateTimeString()]);
                        $key = fn (CarbonImmutable $at) => 'next:ld_'.$lead->id.':'.$at->getTimestamp();
                        DB::table('lead_assistant_marks')->where('workspace_id', $workspace->id)->where('item_key', $key($from))->update(['item_key' => $key($to)]);
                    }
                });
        }
    }
};
