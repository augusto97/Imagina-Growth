<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Salud de cada canal (0.77.0, `Messaging\Support\ChannelHealth`):
 *
 * - `send_failures`: envíos seguidos que fallaron por culpa de la cuenta (la clave, el permiso, el saldo, una sanción). Un
 *   envío bueno lo vuelve a 0 y solo se escribe si había fallas.
 * - `problem` y `problem_since`: qué le pasa a la cuenta (`ChannelFault`) y desde cuándo; null = funciona. No cambia
 *   `status`: se siguen mandando pruebas para saber cuándo vuelve.
 * - `restriction`: lo que Meta le prohibió a la cuenta de WhatsApp y hasta cuándo (`WhatsAppRestriction`).
 * - `inbound_synced_at`: hasta cuándo se revisó en Imagina Whats que no falte ningún mensaje de los clientes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->unsignedSmallInteger('send_failures')->default(0)->after('last_error');
            $table->string('problem', 24)->nullable()->after('send_failures');
            $table->timestamp('problem_since')->nullable()->after('problem');
            $table->json('restriction')->nullable()->after('problem_since');
            $table->timestamp('inbound_synced_at')->nullable()->after('restriction');
        });
    }

    public function down(): void
    {
        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->dropColumn(['send_failures', 'problem', 'problem_since', 'restriction', 'inbound_synced_at']);
        });
    }
};
