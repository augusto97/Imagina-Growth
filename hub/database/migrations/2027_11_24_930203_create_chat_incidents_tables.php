<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Muchos escriben por lo mismo» (0.93.0, modelo-de-datos.md §5, docs/diseno/reglas-y-ritmo.md §4).
 *
 * `chat_incidents`: un problema por el que escriben varias personas. No guarda ningún mensaje: su nombre, unas palabras sueltas que tienen en
 * común casi todos y las cifras.
 * - `name`: el que le puso la IA («el cupón NAVIDAD no funciona»); vacío, se dice con `labels`.
 * - `words`: con las que se reconoce al que escriba después (`IncidentWords`); `labels`, esas palabras como las escribe la gente.
 * - `usual`: cuántas personas escriben por eso un día cualquiera a esa hora; `threshold`: desde cuántas dejó de ser normal.
 * - `known_by`: a quienes ya no se les avisa más de este («Ya lo sé»).
 * - `round`: cuántas veces ha subido; `ended_at`: cuándo dejaron de escribir por eso.
 *
 * `chat_incident_chats`: qué chats fueron. Sin clave única: al unir dos contactos, el chat que queda recibe lo de los dos.
 *
 * `inbox_bulk_sends.quick_reply_id` puede ir vacío: a quienes escriben por lo mismo se les contesta con un mensaje escrito en el momento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_incidents', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('name', 160)->nullable();
            $table->json('words');
            $table->json('labels');
            $table->boolean('failing')->default(false);
            $table->unsignedInteger('people')->default(0);
            $table->decimal('usual', 8, 2)->default(0);
            $table->unsignedInteger('threshold')->default(0);
            $table->unsignedSmallInteger('round')->default(1);
            $table->timestamp('started_at');
            $table->timestamp('last_at');
            $table->timestamp('ended_at')->nullable();
            $table->json('known_by')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'ended_at'], 'chat_incidents_open');
            $table->index('started_at', 'chat_incidents_started');
            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
        });

        Schema::create('chat_incident_chats', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->char('incident_id', 26);
            $table->char('conversation_id', 26);
            $table->timestamp('wrote_at'); // la última vez que escribió por eso
            $table->timestamp('created_at')->nullable();
            $table->index(['incident_id', 'conversation_id'], 'chat_incident_chats_incident');
            $table->index('conversation_id', 'chat_incident_chats_chat');
            $table->index('workspace_id', 'chat_incident_chats_workspace');
            $table->foreign('incident_id')->references('id')->on('chat_incidents')->cascadeOnDelete();
            $table->foreign('conversation_id')->references('id')->on('conversations')->cascadeOnDelete();
        });

        Schema::table('inbox_bulk_sends', fn (Blueprint $table) => $table->char('quick_reply_id', 26)->nullable()->change());
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_incident_chats');
        Schema::dropIfExists('chat_incidents');
    }
};
