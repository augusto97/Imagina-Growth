<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los archivos de un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.1): fotos y documentos del cliente o del equipo. Viven en el disco
 * privado, aparte de los del chat, que vencen antes. `event_id`, el paso de la historia con el que llegaron. `actor`: customer, team o agent.
 * `visible`: el cliente lo ve en su página. El nombre va cifrado: suele traer el de la persona.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_case_files', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('case_id', 26);
            $table->char('event_id', 26)->nullable();
            $table->string('actor', 10);
            $table->char('user_id', 26)->nullable();
            $table->boolean('visible')->default(true);
            $table->string('path', 191);
            $table->text('name');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->timestamp('created_at')->nullable();
            $table->index(['workspace_id', 'case_id', 'id'], 'support_case_files_case');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_case_files');
    }
};
