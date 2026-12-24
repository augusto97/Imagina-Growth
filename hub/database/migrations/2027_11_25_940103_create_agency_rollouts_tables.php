<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Llevar una mejora a varios clientes (0.94.0, docs/diseno/para-la-agencia.md §7): a quién, qué pasó en cada uno y lo que había antes, para
 * deshacerlo durante siete días. Una fila por cliente y por pieza: si uno falla, los demás siguen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_rollouts', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('account_id', 26);
            $table->char('template_id', 26)->nullable();
            $table->string('name', 160);
            $table->string('kind', 16);
            $table->unsignedInteger('version');
            $table->boolean('publish')->default(false);                 // «Publicarla en los que están igual»
            $table->longText('summary')->nullable();                    // qué cambia, en palabras
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
            $table->index(['template_id', 'created_at']);
            $table->index('account_id');
        });

        Schema::create('agency_rollout_clients', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('rollout_id', 26);
            $table->char('workspace_id', 26);
            $table->string('unit', 80)->default('main');
            $table->string('kind', 16);
            $table->string('action', 12);                               // update | merge | replace | add
            $table->string('status', 12)->default('pending');           // pending | draft | waiting | live | failed | skipped | undone
            $table->string('doing', 12)->nullable();                    // lo que está en la cola: apply | publish | undo. Si el proceso muere, se retoma
            $table->boolean('forced')->default(false);                  // «Deshacer de todas formas»
            $table->char('asked_by', 26)->nullable();                   // quién pidió lo último: sale en el registro del cliente
            $table->string('piece_id', 40)->nullable();
            $table->string('piece_name', 160)->nullable();
            $table->longText('kept')->nullable();                       // lo que cambiaron los dos y se quedó como lo tenía el cliente
            $table->longText('notes')->nullable();
            $table->string('error', 500)->nullable();
            $table->string('ask', 24)->nullable();                      // qué hay que decidir antes de deshacer: changed_since | turned_on
            $table->longText('before')->nullable();                     // cifrado: cómo estaba, para deshacer; se borra a los siete días
            $table->longText('after')->nullable();                      // cifrado: lo que falta por publicar y lo que se creó
            $table->char('after_hash', 40)->nullable();                 // huella de como quedó: si es otra, la volvieron a cambiar
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
            $table->unique(['rollout_id', 'workspace_id', 'unit']);
            $table->index(['workspace_id', 'status']);
            $table->index(['doing', 'updated_at']);
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_rollout_clients');
        Schema::dropIfExists('agency_rollouts');
    }
};
