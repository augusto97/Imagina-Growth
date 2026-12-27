<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los avisos de pago del banco que llegan por correo (0.96.0, docs/diseno/correo-que-entra.md §5):
 *
 * - `bank_notice_senders`: el banco, que aquí es el dominio que firma sus correos. Uno que no lo firme él no propone ni confirma nada.
 * - `bank_notice_patterns`: cómo se lee cada tipo de aviso de ese banco, o cuáles no son de plata que entra.
 * - `bank_payments`: cada pago que avisó el banco, de quién era y quién lo confirmó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_notice_senders', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('domain', 190);                      // el que firma: `inbound_emails.signed_by`
            $table->string('name', 80);                         // como lo llama el negocio
            $table->text('recipients')->nullable();             // cifrado: a qué correos del negocio le escribe el banco
            $table->boolean('auto_confirm')->default(false);
            $table->decimal('auto_cap', 14, 2)->nullable();     // hasta cuánto se confirma solo
            $table->char('auto_by', 26)->nullable();            // quién lo prendió
            $table->timestamp('auto_at')->nullable();
            $table->string('auto_off_reason', 20)->nullable();  // por qué se apagó solo: undone
            $table->timestamp('auto_off_at')->nullable();
            $table->timestamp('asked_at')->nullable();          // ya se dijo que hay uno que no se entiende; se borra al enseñarlo
            $table->timestamps();
            $table->unique(['workspace_id', 'domain']);
        });

        Schema::create('bank_notice_patterns', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('sender_id', 26);
            $table->string('kind', 10);                         // income | ignore
            $table->mediumText('ways');                         // cifrado: qué rodea a cada dato (`NoticeReader`)
            $table->json('style')->nullable();                  // con qué separa los miles y los decimales
            $table->unsignedInteger('times_read')->default(0);
            $table->timestamp('last_read_at')->nullable();
            $table->char('taught_by', 26)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'sender_id']);
        });

        Schema::create('bank_payments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('sender_id', 26)->nullable();
            $table->char('inbound_email_id', 26)->nullable();   // el correo; se borra a los 30 días de resuelto
            $table->char('mail_key', 64);                       // el mismo correo cuenta una vez, aunque llegue a dos direcciones
            $table->string('state', 12);                        // unread | unproven | open | confirmed | dismissed
            $table->string('reason', 20)->nullable();           // por qué no se leyó (new, changed, recipient) o por qué se descartó (not_sale, repeated)
            $table->string('domain', 190);                      // quién lo firmó o, si no se pudo comprobar, quién dice ser
            $table->string('covers', 60)->default('');          // qué cabeceras firmó: subject, to, date
            $table->boolean('to_proven')->default(false);       // iba dirigido a un correo del negocio, y eso lo firmó el banco
            $table->decimal('amount', 14, 2)->nullable();
            $table->char('currency', 3)->nullable();
            $table->text('payer')->nullable();                  // cifrado: el nombre, como lo escribe el banco
            $table->text('reference')->nullable();              // cifrado
            $table->char('reference_bidx', 64)->nullable();     // índice ciego: la misma referencia es el mismo pago
            $table->timestamp('paid_at')->nullable();           // cuándo entró, según el banco
            $table->timestamp('sent_at');                       // cuándo lo avisó
            $table->char('maybe_same_as', 26)->nullable();      // puede ser el mismo pago que este otro: lo dice una persona
            $table->string('target_kind', 10)->nullable();      // order | link | balance | quote | lead
            $table->char('target_id', 26)->nullable();
            $table->char('record_id', 26)->nullable();          // el cobro que quedó anotado (`payment_links`)
            $table->char('contact_id', 26)->nullable();
            $table->char('conversation_id', 26)->nullable();
            $table->boolean('was_clear')->default(false);       // la app lo había propuesto, sola y sin dudas
            $table->boolean('auto')->default(false);            // lo confirmó la app
            $table->char('resolved_by', 26)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->char('undone_by', 26)->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'mail_key']);
            $table->index(['workspace_id', 'state', 'sent_at']);
            $table->index(['workspace_id', 'contact_id']);
            $table->index(['workspace_id', 'conversation_id']);
            $table->index(['workspace_id', 'sender_id', 'resolved_at']);
            $table->index(['workspace_id', 'target_kind', 'target_id']);
            $table->index('inbound_email_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_payments');
        Schema::dropIfExists('bank_notice_patterns');
        Schema::dropIfExists('bank_notice_senders');
    }
};
