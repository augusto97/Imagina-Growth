<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuántos días hábiles tardó la respuesta de un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.5). Se anota al resolverlo, con el calendario
 * del país de ese día, y se borra si se vuelve a abrir: así «días que tardan» es un promedio y no miles de cuentas. El índice es el de las
 * cifras del periodo y el de «Resueltos».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_cases', function (Blueprint $table) {
            $table->unsignedSmallInteger('took')->nullable()->after('resolved_by');
            $table->index(['workspace_id', 'status', 'resolved_at', 'due_at', 'took'], 'support_cases_resolved');
        });
    }

    public function down(): void
    {
        Schema::table('support_cases', function (Blueprint $table) {
            $table->dropIndex('support_cases_resolved');
            $table->dropColumn('took');
        });
    }
};
