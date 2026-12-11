<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Del anuncio al chat y a la venta (0.29.0, revisión de módulos R4): cada chat que llega de un anuncio de Meta (clic a
 * WhatsApp con `ctwa_clid`, o el `referral` de Messenger e Instagram) deja una fila con el anuncio, sin datos personales;
 * el `payload` del mensaje va cifrado y no se puede consultar en lote. El gasto suma el nombre del anuncio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_chat_arrivals', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->char('contact_id', 26);
            $table->char('conversation_id', 26)->nullable();
            $table->char('message_id', 26)->unique();
            $table->string('channel', 16);
            $table->string('platform', 16)->default('meta');
            $table->string('source_type', 20)->nullable();   // ad | post (WhatsApp) · ads (Messenger e Instagram)
            $table->string('ad_id', 60)->nullable();          // null: el anuncio no vino (chats de WhatsApp de antes de la 0.29.0)
            $table->boolean('has_click_id')->default(false);
            $table->timestamp('arrived_at');
            $table->index(['workspace_id', 'arrived_at']);
            $table->index(['workspace_id', 'contact_id', 'arrived_at']);
        });

        Schema::table('ad_spend_daily', function (Blueprint $table) {
            $table->string('ad_name', 255)->nullable()->after('ad_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_chat_arrivals');
        Schema::table('ad_spend_daily', function (Blueprint $table) {
            $table->dropColumn('ad_name');
        });
    }
};
