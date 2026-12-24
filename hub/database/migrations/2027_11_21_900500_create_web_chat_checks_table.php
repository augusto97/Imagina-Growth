<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comprobar quién es en el chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6): una fila por cada vez que se le
 * pide y por cada código que pide. Ni el código (solo su huella) ni el correo o el teléfono al que va (solo su índice ciego y
 * tapado, `m•••@dominio.co`) quedan en claro.
 *
 * `contact_id` es la persona cuando ese dato es de alguien; si no es de nadie queda vacío y ningún código sirve. Es algo que
 * solo sabe el hub: el navegador recibe lo mismo en los dos casos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_chat_checks', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('site_id', 26);
            $table->char('conversation_id', 26);
            $table->char('contact_id', 26)->nullable();
            $table->string('asked_by', 8);                       // agent | team | visitor | store (entró con su cuenta de la tienda)
            $table->char('asked_user_id', 26)->nullable();       // quién del equipo la pidió
            $table->char('message_id', 26)->nullable();          // lo que había preguntado
            $table->string('channel', 12)->nullable();           // email | whatsapp | session; vacío: todavía no escribe su dato
            $table->char('to_bidx', 64)->nullable();
            $table->string('to_mask', 120)->nullable();
            $table->char('code_hash', 64)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('send_error', 40)->nullable();        // por qué no salió (solo lo ve el equipo)
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->char('from_message_id', 26)->nullable();     // desde qué mensaje ve el chat ese navegador
            $table->timestamp('ended_at')->nullable();           // la cerró, se comprobó con otro código o salió
            $table->timestamps();
            $table->index(['workspace_id', 'conversation_id', 'verified_at'], 'web_chat_checks_chat');
            $table->index(['workspace_id', 'contact_id'], 'web_chat_checks_contact');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_chat_checks');
    }
};
