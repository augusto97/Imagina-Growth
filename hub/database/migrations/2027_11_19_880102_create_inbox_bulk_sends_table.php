<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una respuesta rápida enviada a varios chats (0.88.0, docs/diseno/equipo-en-orden.md §2.3, `Actions\SendToChats`): quién la mandó, cómo
 * era la respuesta en ese momento, en qué va cada chat y qué pasó con los pasos. Sin textos ni datos de los clientes: solo los
 * identificadores de los chats y sus mensajes. Se borra a los 30 días (`igr:retention:purge`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_bulk_sends', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('user_id', 26);                    // quién la mandó
            $table->char('quick_reply_id', 26);
            $table->char('request_key', 36)->nullable();    // la clave del panel: dos toques son un solo envío
            $table->json('reply');                          // la respuesta tal como se mostró antes de enviar
            $table->string('status', 12);                   // running | done | stopped
            $table->json('items');                          // por chat, `BulkSend` (`Item`): en qué va, por qué no salió, su mensaje y a quién pasó
            $table->unsignedSmallInteger('total');
            $table->timestamp('next_at')->nullable();       // cuándo tenía que seguir: si pasó, `igr:inbox:later` lo retoma
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'user_id', 'created_at'], 'inbox_bulk_sends_recent');
            $table->index(['status', 'next_at'], 'inbox_bulk_sends_due');
            $table->unique(['workspace_id', 'request_key'], 'inbox_bulk_sends_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_bulk_sends');
    }
};
