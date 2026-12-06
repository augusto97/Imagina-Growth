<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión 0.16.0 «Escucha, ve y cobra» (inteligencia.md §6.13, modulos.md M11):
 *
 * - `conversation_notes.for_ai`: una nota del equipo marcada «Para la IA» es una instrucción que el agente lee en el
 *   contexto del turno de ese chat (nunca en el system). `ai_cleared_at`: cuándo dejó de valer (la quitaron o se cerró
 *   el chat); la nota sigue en la historia.
 * - `orders.pay_url`: el enlace «pagar este pedido» de WooCommerce que llega con `order.payment_pending` (eventos.md),
 *   cifrado. El agente y el equipo lo ofrecen a quien tiene un pedido pendiente de pago; se borra al pagarse.
 *
 * La transcripción de las notas de voz y lo que la IA ve en una foto o un PDF van dentro de `messages.payload`
 * (cifrado, `transcript` y `vision`), sin columnas nuevas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_notes', function (Blueprint $table) {
            $table->boolean('for_ai')->default(false)->after('body');
            $table->timestamp('ai_cleared_at')->nullable()->after('for_ai');
            $table->index(['conversation_id', 'for_ai'], 'conversation_notes_for_ai');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->text('pay_url')->nullable()->after('payment_method_title'); // cifrado
        });
    }

    public function down(): void
    {
        Schema::table('conversation_notes', function (Blueprint $table) {
            $table->dropIndex('conversation_notes_for_ai');
            $table->dropColumn(['for_ai', 'ai_cleared_at']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('pay_url');
        });
    }
};
