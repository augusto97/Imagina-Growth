<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una hora apartada mientras llega el pago (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.3 y §7.1). Vive en su
 * propia tabla para que ningún informe, límite ni recordatorio la cuente como cita. Al confirmarse, la cita nace con el
 * mismo `id` y el mismo `manage_token`: el enlace que ya tiene la persona sigue sirviendo.
 *
 * `held_until` es hasta cuándo ocupa el horario (`pay_until` más un margen): el hueco se libera al pasar esa hora aunque
 * la tarea programada no haya corrido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_holds', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('contact_id', 26);
            $table->char('service_id', 26);
            $table->char('staff_id', 26)->nullable();
            $table->char('conversation_id', 26)->nullable();
            $table->char('site_id', 26)->nullable();
            $table->char('lead_id', 26)->nullable();
            $table->char('payment_link_id', 26)->nullable();
            $table->char('created_by', 26)->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('status', 12)->default('held');
            $table->string('end_reason', 16)->nullable();
            $table->string('channel', 16);
            $table->decimal('price', 18, 2);
            $table->char('currency', 3);
            $table->timestamp('pay_until');
            $table->timestamp('held_until');
            $table->timestamp('extended_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('notes')->nullable();
            $table->text('answers')->nullable();
            $table->json('source')->nullable();
            $table->text('manage_token')->nullable();
            $table->char('manage_token_hash', 64)->nullable();
            $table->timestamps();
            $table->index(['status', 'held_until'], 'booking_holds_due');
            $table->index(['workspace_id', 'staff_id', 'starts_at'], 'booking_holds_slot');
            $table->index(['workspace_id', 'contact_id', 'status'], 'booking_holds_contact');
            $table->index(['workspace_id', 'manage_token_hash'], 'booking_holds_token');
            $table->index('payment_link_id', 'booking_holds_link');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_holds');
    }
};
