<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las suscripciones de la tienda, como están hoy (0.93.0, docs/modelo-de-datos.md): hasta ahora solo quedaban sus eventos y no había cómo saber
 * cuáles se renuevan en cinco días. La llena `SubscriptionProjector` con los `subscription.*` que manda el plugin; las de antes, una sola vez,
 * `igr:subscriptions:fill`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_subscriptions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('workspace_id');
            $table->ulid('site_id');
            $table->string('external_id', 64);
            $table->ulid('contact_id')->nullable();
            $table->string('status', 40);
            $table->timestamp('next_payment_at')->nullable();
            $table->timestamp('dated_at')->nullable()->comment('desde cuándo se sabe esa fecha');
            $table->decimal('total', 18, 2)->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('billing_period', 20)->nullable();
            $table->timestamp('reminded_at')->nullable()->comment('la última vez que una automatización le recordó este cobro');
            $table->timestamp('as_of')->comment('de cuándo es lo que dice esta fila: un evento más viejo no la cambia');
            $table->timestamps();
            $table->unique(['site_id', 'external_id']);
            $table->index(['workspace_id', 'status', 'next_payment_at'], 'store_subscriptions_next');
            $table->index(['workspace_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_subscriptions');
    }
};
