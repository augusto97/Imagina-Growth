<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Posibles duplicados (0.33.0, revisión de módulos K15): el perfil sugiere a las personas con el mismo nombre para
 * fusionarlas; «No es la misma persona» guarda el par (el ID menor primero) para no volver a sugerirlo. Sin datos
 * personales: solo los dos contactos y quién lo dijo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_not_duplicates', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->char('contact_id', 26);
            $table->char('other_id', 26);
            $table->char('user_id', 26)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['workspace_id', 'contact_id', 'other_id']);
            $table->index(['workspace_id', 'other_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_not_duplicates');
    }
};
