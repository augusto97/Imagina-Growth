<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las cotizaciones que hace el negocio (0.92.0, docs/diseno/venta-en-el-chat.md §2). No es lo que pide alguien en el cotizador de la web
 * (`quotes`): esta tiene renglones, precio en firme, y la persona la acepta y la paga en su página.
 *
 * - `number`: seguido por negocio; se le pone al mandarla. Un borrador y una plantilla no llevan.
 * - `version`: la que ve el cliente; sube si algo cambia después de mandarla. `revision`: sube cada vez que se guarda, para que dos
 *   personas no se pisen.
 * - `status`: draft, sent, viewed, accepted, declined, expired o cancelled (retirada).
 * - `owner_id`: quien la mandó; le llegan los avisos.
 * - `valid_days` mientras es borrador; al mandarla quedan `valid_until`, en la fecha del negocio, y `expires_at`, el final de ese día.
 * - Los totales son la copia de `QuoteTotals`: nadie más los escribe.
 * - La aceptación: `accepted_by` (contact, staff o payment), el nombre y la firma cifrados, y `accepted_hash`, la huella de lo que se
 *   aceptó. La copia completa queda en `sales_quote_events`.
 * - `verify`: se le pide un código a la persona antes de aceptar.
 * - `client_id`: lo manda el panel; repetirlo es la misma cotización.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_quotes', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->unsignedInteger('number')->nullable();
            $table->boolean('is_template')->default(false);
            $table->string('title', 120)->nullable();
            $table->char('contact_id', 26)->nullable();
            $table->char('lead_id', 26)->nullable();
            $table->char('conversation_id', 26)->nullable();
            $table->char('owner_id', 26)->nullable();
            $table->char('created_by', 26)->nullable();
            $table->string('created_via', 12);
            $table->string('status', 12)->default('draft');
            $table->unsignedSmallInteger('version')->default(1);
            $table->unsignedInteger('revision')->default(1);
            $table->char('currency', 3);
            $table->string('taxes', 10)->default('none');
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->string('deposit_type', 10)->default('none');
            $table->decimal('deposit_value', 18, 2)->nullable();
            $table->text('terms')->nullable();
            $table->unsignedSmallInteger('valid_days')->nullable();
            $table->date('valid_until')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->decimal('subtotal', 18, 2)->default(0);
            $table->decimal('saved', 18, 2)->default(0);
            $table->decimal('tax', 18, 2)->default(0);
            $table->decimal('total', 18, 2)->default(0);
            $table->decimal('deposit', 18, 2)->default(0);
            $table->boolean('verify')->default(false);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('first_viewed_at')->nullable();
            $table->timestamp('last_viewed_at')->nullable();
            $table->unsignedInteger('views')->default(0);
            $table->timestamp('warned_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->string('accepted_by', 10)->nullable();
            $table->unsignedSmallInteger('accepted_version')->nullable();
            $table->text('accepted_name')->nullable();
            $table->string('signature_kind', 10)->nullable();
            $table->mediumText('signature')->nullable();
            $table->char('accepted_hash', 64)->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->string('decline_reason', 40)->nullable();
            $table->text('decline_note')->nullable();
            $table->string('client_id', 64)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'number'], 'sales_quotes_number');
            $table->unique(['workspace_id', 'client_id'], 'sales_quotes_client');
            $table->index(['workspace_id', 'is_template', 'status', 'created_at'], 'sales_quotes_list');
            $table->index(['workspace_id', 'contact_id'], 'sales_quotes_contact');
            $table->index(['workspace_id', 'lead_id'], 'sales_quotes_lead');
            $table->index(['workspace_id', 'conversation_id'], 'sales_quotes_chat');
            $table->index(['status', 'expires_at'], 'sales_quotes_due');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_quotes');
    }
};
