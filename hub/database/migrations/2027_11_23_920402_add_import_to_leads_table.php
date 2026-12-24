<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.92.0: qué leads vinieron en un archivo de otro programa y cuándo llegaron. Lo que ya había pasado antes de `imported_at` es
 * historia y no suma en ninguna cifra; lo que pase después cuenta como en cualquier lead (`BroughtLeads`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('imported_at')->nullable();
            $table->char('import_id', 26)->nullable();
            $table->index(['workspace_id', 'import_id']);
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'import_id']);
            $table->dropColumn(['imported_at', 'import_id']);
        });
    }
};
