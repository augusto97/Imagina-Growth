<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los avisos de Imagina Proposals (0.80.0, modulos.md M19): una conexión por negocio. `secret` va cifrado y nunca sale en
 * la API; `stages` dice a qué etapa pasa el lead con cada aviso (vacío: solo queda anotado).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_connections', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26)->unique();
            $table->text('secret')->nullable();
            $table->json('stages')->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->string('last_result', 16)->nullable();
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_connections');
    }
};
