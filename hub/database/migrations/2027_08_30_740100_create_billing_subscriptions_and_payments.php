<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cobros de la plataforma con Mercado Pago y PayPal (0.74.0, modulos.md M21). De la cuenta que paga, no de un espacio de
 * trabajo: por eso van por `account_id`.
 *
 * - `billing_subscriptions`: el cobro automático de un plan. Guarda el precio con el que el cliente se suscribió (`lines` y
 *   `amount`): cambiar el precio del plan no cambia lo que ya autorizó.
 * - `billing_payments`: cada pago o intento, de una factura suelta o de una suscripción.
 * - `billing_invoices`: de dónde salió la factura (a mano o en lote, de una suscripción, o la diferencia al subir de plan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_subscriptions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('account_id', 26);
            // Desde qué negocio se activó: a cuál vuelve la persona después de autorizar.
            $table->char('workspace_id', 26)->nullable();
            $table->string('provider', 16); // mercadopago | paypal
            $table->string('external_id', 64)->nullable();
            $table->string('external_plan_id', 64)->nullable();
            $table->boolean('test')->default(false);
            $table->string('status', 16)->default('pending'); // pending | active | past_due | cancelled | expired
            $table->string('plan_id', 40);
            $table->string('cycle', 8)->default('monthly');
            $table->unsignedTinyInteger('months')->default(1);
            $table->string('currency', 3);
            $table->decimal('amount', 14, 2);
            $table->unsignedSmallInteger('businesses')->default(1);
            $table->unsignedSmallInteger('extras')->default(0);
            $table->json('lines');
            // La diferencia de lo que queda del periodo pagado, al subir de plan (se factura aparte cuando se activa).
            $table->decimal('adjustment', 14, 2)->nullable();
            $table->text('payer_email')->nullable(); // cifrado
            $table->text('approve_url')->nullable();
            $table->timestamp('start_at')->nullable(); // primer cobro (null: al autorizar)
            $table->timestamp('apply_at')->nullable(); // cuándo empieza a regir el plan (null: al autorizar)
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('next_charge_at')->nullable();
            $table->timestamp('last_charge_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->boolean('retrying')->default(false);
            $table->string('cancel_mode', 16)->nullable(); // invoices | plan
            $table->string('cancel_reason', 24)->nullable(); // owner | platform | provider | replaced | closed | expired
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('ends_at')->nullable(); // hasta cuándo está pagado
            $table->timestamp('plan_ended_at')->nullable();
            // La pasarela confirmó que no cobra más. Sin esto, la revisión de cada hora lo vuelve a pedir.
            $table->timestamp('provider_ended_at')->nullable();
            $table->char('replaces_id', 26)->nullable();
            $table->char('created_by', 26)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'external_id']);
            $table->index(['account_id', 'status']);
            $table->index(['status', 'next_charge_at']);
        });

        Schema::create('billing_payments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('account_id', 26);
            $table->char('invoice_id', 26)->nullable();
            $table->char('subscription_id', 26)->nullable();
            $table->string('provider', 16);
            $table->string('kind', 16); // checkout | payment | charge
            $table->string('external_id', 64);
            $table->string('payment_id', 64)->nullable(); // el pago de la pasarela dentro del cobro o la orden
            $table->string('status', 16); // started | pending | approved | rejected | reversed | abandoned
            $table->decimal('amount', 14, 2);
            $table->string('currency', 3);
            $table->string('method', 32)->nullable();
            $table->string('review', 24)->nullable(); // duplicate | unapplied | reversed | mismatch: lo debe ver una persona
            $table->timestamp('reviewed_at')->nullable();
            $table->boolean('test')->default(false);
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'kind', 'external_id']);
            $table->index(['account_id', 'created_at']);
            $table->index('invoice_id');
            $table->index('subscription_id');
            $table->index(['status', 'created_at']);
        });

        Schema::table('billing_invoices', function (Blueprint $table) {
            $table->string('source', 16)->default('manual')->after('number'); // manual | subscription | adjustment
            $table->char('subscription_id', 26)->nullable()->after('source');
            $table->string('charge_id', 64)->nullable()->after('subscription_id'); // el cobro de la pasarela que la generó
            $table->index('subscription_id');
        });
    }

    public function down(): void
    {
        Schema::table('billing_invoices', function (Blueprint $table) {
            $table->dropIndex(['subscription_id']);
            $table->dropColumn(['source', 'subscription_id', 'charge_id']);
        });
        Schema::dropIfExists('billing_payments');
        Schema::dropIfExists('billing_subscriptions');
    }
};
