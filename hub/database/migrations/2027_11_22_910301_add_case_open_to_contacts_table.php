<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Si esa persona tiene un caso abierto (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.6): 0 no, 1 una solicitud o una sugerencia, 2 una queja, un
 * reclamo, una devolución o una garantía. Con un 2 no le llegan promociones, y así una campaña lo sabe sin una consulta por persona. Lo escribe
 * `Cases\Support\CaseMark`, contando otra vez sus casos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->unsignedTinyInteger('case_open')->default(0);
        });
        // Un negocio que ya venía usando los casos.
        DB::statement("UPDATE contacts c JOIN (SELECT workspace_id, contact_id, MAX(CASE WHEN kind IN ('complaint', 'claim', 'return', 'warranty') THEN 2 ELSE 1 END) AS mark
            FROM support_cases WHERE contact_id IS NOT NULL AND status IN ('received', 'reviewing', 'waiting') GROUP BY workspace_id, contact_id) s
            ON s.contact_id = c.id AND s.workspace_id = c.workspace_id SET c.case_open = s.mark");
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('case_open');
        });
    }
};
