<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.42.0 «Páginas legales»: los pedidos de borrado de datos que manda Meta cuando alguien quita la app de su cuenta de
 * Facebook (la devolución de llamada de borrado de la app, docs/guias-conexiones.md §5). Es de la plataforma, no de un
 * espacio de trabajo: la persona de Facebook pudo conectar la app en varios. No guarda el identificador de Facebook:
 * solo su HMAC con la clave de la app, para reconocer un pedido repetido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_deletion_requests', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->string('provider', 20);
            $table->char('subject_hash', 64);
            $table->string('confirmation_code', 24)->unique();
            $table->string('status', 20)->default('received');
            $table->unsignedInteger('connections')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['provider', 'subject_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_deletion_requests');
    }
};
