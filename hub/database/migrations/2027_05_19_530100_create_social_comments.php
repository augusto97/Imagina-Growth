<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comentarios de Instagram y Facebook en la bandeja (0.53.0, modulos.md M11, competencia-funciones-2026-12.md).
 *
 * `social_comments`: cada comentario que llega por el webhook de la app de Meta (`feed` de una página, `comments` de una
 * cuenta de Instagram) en una cuenta conectada, para verlo, contestarlo en público, ocultarlo o escribirle por privado
 * desde «Comentarios». Uno por cuenta y comentario (`external_id`). El nombre de quien comenta, el texto y la respuesta van
 * cifrados (`author_name`, `body`, `reply_body`); `post` guarda lo público de la publicación (enlace, texto recortado y
 * foto), que es del negocio. `contact_id` y `conversation_id` solo se llenan cuando se le escribe por privado (por la
 * palabra clave o a mano): comentar no crea un contacto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_comments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('channel_account_id', 26);
            $table->string('network', 10);                         // facebook | instagram
            $table->string('external_id', 80);                     // el ID del comentario en Meta
            $table->string('post_id', 80)->nullable();             // la publicación (o el ID del medio de Instagram)
            $table->string('parent_external_id', 80)->nullable();  // si es una respuesta a otro comentario
            $table->string('author_id', 40);                       // el ID de quien comenta (en el ámbito de la app)
            $table->text('author_name')->nullable();               // cifrado
            $table->text('body')->nullable();                      // cifrado
            $table->string('status', 10)->default('open');         // open | done | removed
            $table->boolean('hidden')->default(false);
            $table->string('keyword', 40)->nullable();             // la palabra de la regla que respondió por privado
            $table->timestamp('private_replied_at')->nullable();
            $table->char('private_replied_by', 26)->nullable();    // null: la respuesta automática por la palabra
            $table->char('contact_id', 26)->nullable();
            $table->char('conversation_id', 26)->nullable();
            $table->text('reply_body')->nullable();                // cifrado: lo que se contestó en público
            $table->string('reply_external_id', 80)->nullable();
            $table->char('replied_by', 26)->nullable();            // null: se contestó desde Facebook o Instagram
            $table->timestamp('replied_at')->nullable();
            $table->json('post')->nullable();                      // {url, text, image}: lo público de la publicación
            $table->timestamp('commented_at');
            $table->timestamps();
            $table->unique(['channel_account_id', 'external_id'], 'social_comments_account_external_unique');
            $table->index(['workspace_id', 'status', 'commented_at'], 'social_comments_ws_status_idx');
            $table->index(['workspace_id', 'contact_id'], 'social_comments_ws_contact_idx');
            $table->index(['channel_account_id', 'post_id'], 'social_comments_account_post_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_comments');
    }
};
