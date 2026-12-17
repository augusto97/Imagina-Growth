<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La IA responde los comentarios (0.65.0, modulos.md M11): lo que hizo con cada comentario nuevo según los ajustes de la
 * cuenta (`channel_accounts.config.comment_ai`).
 *
 * - `ai_status`: `answered` (respondió sola), `review` (dejó la respuesta lista para que alguien la apruebe), `team` (es
 *   para una persona: una queja, no pudo responder sin inventar o Meta no dejó), `hidden` (ocultó spam o un insulto),
 *   `skipped` (no había nada que hacer o la IA no estaba disponible), `dismissed` (alguien descartó lo que propuso) y
 *   `working` mientras la atiende. Null: no pasó por la IA.
 * - `ai_reason`: por qué quedó así (`complaint`, `numbers`, `meta`, `limit`, `unavailable`…); `ai_intent`: qué quería la
 *   persona (`price`, `buy`, `info`, `availability`, `praise`, `complaint`, `spam`, `other`).
 * - `ai_public_draft` y `ai_private_draft`: lo que la IA propone y espera aprobación (cifrados, como el comentario).
 * - `reply_by_ai` y `private_by_ai`: la respuesta pública o el mensaje privado los mandó la IA sola.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_comments', function (Blueprint $table) {
            $table->string('ai_status', 12)->nullable()->after('replied_at');
            $table->string('ai_reason', 16)->nullable()->after('ai_status');
            $table->string('ai_intent', 16)->nullable()->after('ai_reason');
            $table->text('ai_public_draft')->nullable()->after('ai_intent');   // cifrado
            $table->text('ai_private_draft')->nullable()->after('ai_public_draft'); // cifrado
            $table->timestamp('ai_at')->nullable()->after('ai_private_draft');
            $table->boolean('reply_by_ai')->default(false)->after('ai_at');
            $table->boolean('private_by_ai')->default(false)->after('reply_by_ai');
            $table->index(['workspace_id', 'ai_status'], 'social_comments_ws_ai_idx');
        });
    }

    public function down(): void
    {
        Schema::table('social_comments', function (Blueprint $table) {
            $table->dropIndex('social_comments_ws_ai_idx');
            $table->dropColumn(['ai_status', 'ai_reason', 'ai_intent', 'ai_public_draft', 'ai_private_draft', 'ai_at', 'reply_by_ai', 'private_by_ai']);
        });
    }
};
