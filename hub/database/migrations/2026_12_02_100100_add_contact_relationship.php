<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Familia y amigos no son leads (lote 0.4.2, modulos.md M03/M11/M18):
 * - `contacts.relationship`: null (sin definir), customer, personal, team o supplier, con quién y cuándo la marcó.
 * - `conversations.intent_confidence` (la confianza de la intención, para crear leads solo con señales claras) y
 *   `lead_suggested_at` (chat que parece de un cliente, pendiente de confirmar en Leads).
 * - `lead_settings.chat_leads`: auto | suggest | off (antes, el booleano `whatsapp_leads`, que queda en sincronía).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table): void {
            $table->string('relationship', 16)->nullable();
            $table->char('relationship_set_by', 26)->nullable();
            $table->timestamp('relationship_set_at')->nullable();
            $table->index(['workspace_id', 'relationship']);
        });
        Schema::table('conversations', function (Blueprint $table): void {
            $table->decimal('intent_confidence', 3, 2)->nullable();
            $table->timestamp('lead_suggested_at')->nullable();
            $table->index(['workspace_id', 'lead_suggested_at']);
        });
        Schema::table('lead_settings', function (Blueprint $table): void {
            $table->string('chat_leads', 8)->default('auto');
        });
        DB::table('lead_settings')->where('whatsapp_leads', false)->update(['chat_leads' => 'off']);
    }

    public function down(): void
    {
        Schema::table('lead_settings', fn (Blueprint $table) => $table->dropColumn('chat_leads'));
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'lead_suggested_at']);
            $table->dropColumn(['intent_confidence', 'lead_suggested_at']);
        });
        Schema::table('contacts', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'relationship']);
            $table->dropColumn(['relationship', 'relationship_set_by', 'relationship_set_at']);
        });
    }
};
