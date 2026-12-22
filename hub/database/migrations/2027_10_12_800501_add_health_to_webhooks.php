<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un corte del sistema que recibe los webhooks ya no los apaga (0.80.0, modulos.md M19):
 * - webhook_subscriptions: desde cuándo falla (`failing_since`), desde cuándo se guarda en vez de enviar (`holding_since`),
 *   cuándo se vuelve a probar (`next_probe_at`), desde cuándo hay algo guardado (`backlog_since`), cuándo se avisó
 *   (`warned_at`) y por qué quedó en pausa (`paused_reason`: `failing`, o null si la puso una persona).
 * - webhook_deliveries.contact_id: de quién es la entrega, para borrarla con la persona (los avisos de chats y cobros los
 *   genera el hub y no están en ClickHouse).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_subscriptions', function (Blueprint $table) {
            $table->timestamp('failing_since')->nullable();
            $table->timestamp('holding_since')->nullable();
            $table->timestamp('next_probe_at')->nullable();
            $table->timestamp('backlog_since')->nullable();
            $table->timestamp('warned_at')->nullable();
            $table->string('paused_reason', 16)->nullable();
            $table->index('backlog_since', 'webhook_subscriptions_backlog');
        });
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->char('contact_id', 26)->nullable();
            $table->index(['workspace_id', 'contact_id'], 'webhook_deliveries_contact');
        });
    }

    public function down(): void
    {
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->dropIndex('webhook_deliveries_contact');
            $table->dropColumn('contact_id');
        });
        Schema::table('webhook_subscriptions', function (Blueprint $table) {
            $table->dropIndex('webhook_subscriptions_backlog');
            $table->dropColumn(['failing_since', 'holding_since', 'next_probe_at', 'backlog_since', 'warned_at', 'paused_reason']);
        });
    }
};
