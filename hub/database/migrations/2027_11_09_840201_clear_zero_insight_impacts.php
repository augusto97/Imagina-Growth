<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Las recomendaciones que se guardaron con «$0 en juego» (revisadas antes de tener ventas) quedan sin dinero estimado, como
 * las nuevas (0.84.0): las semanales no se vuelven a revisar hasta el domingo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('insights')->where('estimated_impact_ws', 0)->update([
            'estimated_impact_ws' => null,
            'impact_assumptions' => DB::raw("JSON_SET(impact_assumptions, '$.formula', NULL)"),
        ]);
    }

    public function down(): void
    {
        // Un «$0» no se repone: no decía nada.
    }
};
