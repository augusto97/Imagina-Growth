<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los archivos de un lead (0.92.0, docs/diseno/venta-en-el-chat.md §7): los que se guardaron desde el chat y los que subió el equipo. Son
 * una copia aparte: no se van cuando se vencen los archivos del chat. Se borran con la persona, con el lead y con el negocio.
 *
 * - `name`: cifrado, puede traer el nombre de alguien.
 * - `message_id` y `conversation_id`: de qué mensaje y de qué chat salió; null si lo subió el equipo.
 * - `sha256`: la huella del contenido. El mismo archivo no se guarda dos veces en un lead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_files', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('lead_id', 26);
            $table->char('contact_id', 26);
            $table->char('conversation_id', 26)->nullable();
            $table->char('message_id', 26)->nullable();
            $table->char('added_by', 26)->nullable();
            $table->string('path', 191);
            $table->text('name');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->char('sha256', 64);
            $table->timestamp('created_at')->nullable();
            $table->unique(['workspace_id', 'lead_id', 'sha256'], 'lead_files_once');
            $table->index(['workspace_id', 'contact_id'], 'lead_files_contact');
            $table->index(['workspace_id', 'conversation_id'], 'lead_files_chat');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_files');
    }
};
