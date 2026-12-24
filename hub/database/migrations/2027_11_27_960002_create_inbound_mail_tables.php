<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El correo que entra (0.96.0, docs/diseno/correo-que-entra.md §8).
 *
 * - `inbound_mailboxes`: cada dirección a la que un negocio reenvía sus correos. Es también una cuenta de la bandeja (`channel_accounts` con
 *   `provider = mailbox`), que recibe y no envía: `Email\Mailbox\Mailboxes` las maneja juntas. `local_part` es lo de antes de la «@» y no se
 *   repite en toda la plataforma; `public_address` es la del negocio (ventas@…), la que ve el cliente cuando se le responde.
 * - `inbound_emails`: cada correo que llegó, qué se hizo con él y por qué. Lo que dice va cifrado. El correo entero se guarda aparte
 *   (`MailVault`) mientras se lee y, si no fue un chat, hasta 30 días. El que fue un chat queda aquí como venía (`content`), sin sus
 *   archivos, que ya están en el chat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbound_mailboxes', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('channel_account_id', 26)->unique();
            $table->string('local_part', 64)->unique();
            $table->string('public_address', 190)->nullable();
            $table->boolean('bank_notices')->default(false);    // aquí llegan avisos del banco (§5)
            $table->timestamp('verified_at')->nullable();       // cuándo llegó el primero: ya funciona
            $table->timestamp('last_received_at')->nullable();
            $table->timestamps();
            $table->index('workspace_id');
        });

        Schema::create('inbound_emails', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('mailbox_id', 26);
            $table->char('mail_key', 64);                       // el Message-ID (o el correo entero, si no trae), en sha256
            $table->string('state', 12)->default('received');   // received | chat | other | taken
            $table->string('kind', 12)->nullable();             // person | automatic | bulk | bounce (`MailKind`)
            $table->string('reason', 40)->nullable();           // por qué no es un chat
            $table->string('signed_by', 190)->nullable();       // el dominio que lo firmó, si es el de quien dice que lo escribió
            $table->char('writer_bidx', 64)->nullable();        // índice ciego de la dirección de quien escribe
            $table->text('writer')->nullable();                 // cifrado: {email, name}
            $table->text('subject')->nullable();                // cifrado
            $table->text('envelope')->nullable();               // cifrado: message_id, references, to, cc
            $table->mediumText('content')->nullable();          // comprimido y cifrado: «Ver el correo original» y «Ver lo anterior»
            $table->boolean('stored')->default(false);          // el correo entero sigue guardado (`MailVault`)
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedInteger('size')->default(0);
            $table->char('contact_id', 26)->nullable();
            $table->char('conversation_id', 26)->nullable();
            $table->char('message_id', 26)->nullable();
            $table->timestamp('received_at');
            $table->timestamps();
            $table->unique(['mailbox_id', 'mail_key']);
            $table->index(['workspace_id', 'state', 'received_at']);
            $table->index(['workspace_id', 'contact_id']);
            $table->index(['workspace_id', 'writer_bidx']);
            $table->index(['state', 'updated_at']);             // los que se cortaron a mitad, de todos los negocios
            $table->index('message_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_emails');
        Schema::dropIfExists('inbound_mailboxes');
    }
};
