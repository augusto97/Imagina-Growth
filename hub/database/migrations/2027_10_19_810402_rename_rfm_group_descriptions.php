<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Los grupos RFM ya creados dicen «grupo», como el resto del panel (0.81.0): solo cambia el principio de la descripción de fábrica. */
return new class extends Migration
{
    private const OLD = 'Segmento RFM.';

    private const NEW = 'Grupo según sus compras (RFM).';

    public function up(): void
    {
        $this->swap(self::OLD, self::NEW);
    }

    public function down(): void
    {
        $this->swap(self::NEW, self::OLD);
    }

    private function swap(string $from, string $to): void
    {
        DB::table('segments')->where('system_key', 'like', 'rfm\_%')->where('description', 'like', $from.'%')
            ->update(['description' => DB::raw('REPLACE(description, '.DB::getPdo()->quote($from).', '.DB::getPdo()->quote($to).')')]);
    }
};
