<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preguntas y respuestas en la ficha del producto (0.56.0, modulos.md M15, api-connector.md §6 `product.qa.set`).
 *
 * `product_questions`: cada pregunta con su respuesta de un producto del catálogo (`product_id` es el `products.id` del
 * hub), escrita a mano o tomada de un chat (`source = chat`, con `conversation_id` y `message_id` solo para saber de
 * dónde salió). Solo guarda el texto que una persona aprobó: no lleva datos personales, por eso borrar el contacto no la
 * borra (solo quita `conversation_id` y `message_id`). `status`: `draft`, `published` (sale en la ficha) u `hidden`;
 * `position` ordena las de un producto. Lo publicado de un producto viaja completo al sitio con `product.qa.set`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_questions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('site_id', 26);
            $table->char('product_id', 26);                       // products.id del hub
            $table->string('question', 300);
            $table->string('answer', 1000)->nullable();          // un borrador puede no tener respuesta todavía
            $table->string('status', 10)->default('draft');      // draft | published | hidden
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('source', 10)->default('manual');     // chat | manual
            $table->char('conversation_id', 26)->nullable();
            $table->char('message_id', 26)->nullable();
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'product_id', 'status', 'position'], 'product_questions_ws_product_idx');
            $table->index(['workspace_id', 'status', 'updated_at'], 'product_questions_ws_status_idx');
            $table->index(['workspace_id', 'conversation_id'], 'product_questions_ws_conversation_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_questions');
    }
};
