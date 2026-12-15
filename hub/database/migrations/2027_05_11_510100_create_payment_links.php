<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cobro sin WooCommerce (0.51.0, competencia-funciones-2026-12.md, modulos.md M11 y M18).
 *
 * `payment_accounts`: la cuenta de Mercado Pago o de Wompi de cada negocio (una por pasarela). Las llaves van cifradas
 * en `config`; nunca salen en la API.
 *
 * `payment_links`: cada enlace de pago o anticipo que salió desde un chat o un lead, con su estado. Al pagarse (la
 * pasarela lo confirma y el hub lo vuelve a consultar con la llave del negocio) gana el lead y cuenta en las ventas
 * desde conversaciones. Sin datos personales: el concepto lo escribe el equipo y el pagador no se guarda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_accounts', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('provider', 20);                        // mercadopago | wompi
            $table->string('name', 120)->nullable();               // el nombre de la cuenta en la pasarela
            $table->string('mode', 12)->default('production');     // production | test
            $table->text('config');                                // cifrado: llaves y secretos
            $table->string('external_id', 64)->nullable();         // el usuario de Mercado Pago o el comercio de Wompi
            $table->char('currency', 3);
            $table->char('country', 2)->nullable();
            $table->boolean('is_default')->default(false);
            $table->string('status', 12)->default('active');       // active | error
            $table->string('last_error', 255)->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'provider'], 'payment_accounts_ws_provider_unique');
        });

        Schema::create('payment_links', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('payment_account_id', 26);
            $table->string('provider', 20);
            $table->char('contact_id', 26)->nullable();
            $table->char('conversation_id', 26)->nullable();
            $table->char('lead_id', 26)->nullable();
            $table->string('kind', 10)->default('payment');        // payment | deposit
            $table->string('concept', 120);
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3);
            $table->string('url', 500)->nullable();
            $table->string('external_id', 64)->nullable();         // la preferencia de Mercado Pago o el enlace de Wompi
            $table->string('status', 12)->default('pending');      // pending | paid | expired | cancelled
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->decimal('paid_amount', 14, 2)->nullable();
            $table->string('provider_payment_id', 64)->nullable(); // el pago de Mercado Pago o la transacción de Wompi
            $table->string('payment_method', 40)->nullable();      // PSE, Nequi, tarjeta…
            $table->string('counts_in', 8)->nullable();            // lead | charge: dónde cuenta el dinero al pagarse
            $table->char('message_id', 26)->nullable();
            $table->string('created_via', 10)->default('inbox');   // inbox | lead
            $table->char('created_by', 26)->nullable();
            $table->timestamp('checked_at')->nullable();           // la última consulta a la pasarela sin aviso
            $table->timestamps();
            $table->index(['workspace_id', 'contact_id'], 'payment_links_ws_contact_idx');
            $table->index(['workspace_id', 'lead_id'], 'payment_links_ws_lead_idx');
            $table->index(['workspace_id', 'status', 'paid_at'], 'payment_links_ws_status_idx');
            $table->index(['status', 'created_at'], 'payment_links_status_created_idx');
            $table->index(['payment_account_id', 'external_id'], 'payment_links_account_external_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_links');
        Schema::dropIfExists('payment_accounts');
    }
};
