<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bloquear a quien molesta (0.80.0, modulos.md M11): el chat en silencio, quién lo bloqueó y hasta dónde llega el bloqueo
 * (`Messaging\Support\ChatBlock`): `provider` (también en WhatsApp, Messenger o Instagram), `window` (WhatsApp solo deja
 * bloquear a quien escribió en 24 horas: se hace cuando vuelva a escribir), `here` (el canal no lo permite) o `failed`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('blocked_at')->nullable();
            $table->char('blocked_by', 26)->nullable();
            $table->string('blocked_scope', 12)->nullable();
            $table->index(['workspace_id', 'blocked_at'], 'conversations_blocked_idx');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_blocked_idx');
            $table->dropColumn(['blocked_at', 'blocked_by', 'blocked_scope']);
        });
    }
};
