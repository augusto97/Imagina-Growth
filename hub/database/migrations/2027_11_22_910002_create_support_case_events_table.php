<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La historia de cada caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.1). Solo se agrega.
 *
 * - `actor`: team, customer, agent (la IA) o app. `user_id`, si fue alguien del equipo.
 * - `visible`: el cliente lo ve en su página. Una nota del equipo, nunca.
 * - `body` va cifrado: la nota, lo que se le escribió o lo que agregó. `data`, sin datos personales.
 * - `sent_by` y `message_id`: por dónde salió lo que se le escribió. Nace en `pending` y es lo único que se completa después: chat,
 *   whatsapp, template, email, o page si no había cómo escribirle. null: no había nada que mandarle.
 * - `client_id`: repetir el mismo envío no lo escribe dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_case_events', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('case_id', 26);
            $table->string('kind', 12);
            $table->string('actor', 10);
            $table->char('user_id', 26)->nullable();
            $table->boolean('visible')->default(false);
            $table->mediumText('body')->nullable();
            $table->json('data')->nullable();
            $table->string('sent_by', 10)->nullable();
            $table->char('message_id', 26)->nullable();
            $table->string('client_id', 64)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['workspace_id', 'client_id'], 'support_case_events_client');
            $table->index(['workspace_id', 'case_id', 'id'], 'support_case_events_case');
            $table->index(['sent_by', 'created_at'], 'support_case_events_pending');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_case_events');
    }
};
