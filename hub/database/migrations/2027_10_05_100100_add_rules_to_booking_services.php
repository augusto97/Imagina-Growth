<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reglas de cada servicio de la agenda (0.79.0, docs/diseno/acciones-chat-citas-pago.md §10): quién puede reservarlo,
 * dónde se muestra, cuántas veces y si se paga antes. Los servicios que ya existen quedan como estaban: abiertos, en la
 * página y en el chat, sin pago.
 *
 * - `access_rule` y `free_rule`: `{"tags": [], "segments": []}` (basta con cumplir una).
 * - `max_per_contact_days` null: el máximo es en total. `payment_account_id` null: la cuenta de cobros preferida.
 * - `refund_hours`: se devuelve si cancela con esas horas o más; null, no se devuelve.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_services', function (Blueprint $table) {
            $table->string('access', 12)->default('public')->after('questions');
            $table->json('access_rule')->nullable()->after('access');
            $table->boolean('on_page')->default(true)->after('access_rule');
            $table->boolean('on_chat')->default(true)->after('on_page');
            $table->string('offer_when', 300)->nullable()->after('on_chat');
            $table->unsignedTinyInteger('max_per_contact')->nullable()->after('offer_when');
            $table->unsignedSmallInteger('max_per_contact_days')->nullable()->after('max_per_contact');
            $table->string('payment_mode', 10)->default('none')->after('max_per_contact_days');
            $table->unsignedSmallInteger('hold_minutes')->default(30)->after('payment_mode');
            $table->json('free_rule')->nullable()->after('hold_minutes');
            $table->char('payment_account_id', 26)->nullable()->after('free_rule');
            $table->unsignedSmallInteger('refund_hours')->nullable()->default(24)->after('payment_account_id');
        });
    }

    public function down(): void
    {
        Schema::table('booking_services', function (Blueprint $table) {
            $table->dropColumn(['access', 'access_rule', 'on_page', 'on_chat', 'offer_when', 'max_per_contact', 'max_per_contact_days',
                'payment_mode', 'hold_minutes', 'free_rule', 'payment_account_id', 'refund_hours']);
        });
    }
};
