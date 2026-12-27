<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un chat por hilo de correo (0.96.0, docs/diseno/correo-que-entra.md §3). En los demás canales hay **un** chat por cuenta y persona; en el
 * correo, uno por tema: la respuesta vuelve al mismo y un asunto nuevo abre otro.
 *
 * - `thread_key`: vacío en los canales de siempre (y ahí la base sigue sin dejar repetir el chat de una persona); en el correo, el hilo
 *   (`Email\Mailbox\MailThread::key`).
 * - `subject` (cifrado): el asunto con el que empezó.
 *
 * Primero la única nueva y después se quita la de antes: nunca queda un momento sin ella.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('thread_key', 64)->default('')->after('channel_account_id');
            $table->text('subject')->nullable()->after('thread_key');
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->unique(['channel_account_id', 'contact_id', 'thread_key'], 'conversations_account_contact_thread_unique');
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropUnique('conversations_channel_account_id_contact_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', fn (Blueprint $table) => $table->unique(['channel_account_id', 'contact_id']));
        Schema::table('conversations', fn (Blueprint $table) => $table->dropUnique('conversations_account_contact_thread_unique'));
        Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn(['thread_key', 'subject']));
    }
};
