<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El enlace personal de la agenda (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.3 y §10): abre la página como esa
 * persona, para que vea lo que solo ella puede reservar. El enlace en claro solo se muestra al crearlo: aquí queda su
 * huella (`token_hash`). `created_via`: `chat`, `team` o `page` («Pedir mi enlace»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_access_links', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('contact_id', 26);
            $table->char('token_hash', 64)->unique();
            $table->string('created_via', 8);
            $table->char('created_by', 26)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedInteger('uses')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'contact_id'], 'booking_access_links_contact');
            $table->index('expires_at', 'booking_access_links_expires');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_access_links');
    }
};
