<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calidad por asesor (0.88.0, docs/diseno/equipo-en-orden.md §7): la nota de cada chat queda a nombre de quien más escribió, con el mensaje
 * que la explica, el comentario de quien administra y lo que contestó la persona, si pidió que la revisaran y si dejó de contar. Las notas
 * de antes se completan por tandas (`igr:quality:people`): `people_at` vacío es «todavía no se sabe de quién es».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_conversation_scores', function (Blueprint $table) {
            $table->char('user_id', 26)->nullable()->after('contact_id');                      // quien más escribió; vacío: nadie del equipo
            $table->char('evidence_message_id', 26)->nullable()->after('flagged_message_id');  // el mensaje del chat que explica la nota
            $table->timestamp('people_at')->nullable();
            $table->text('comment')->nullable();                // cifrado
            $table->char('commented_by', 26)->nullable();
            $table->timestamp('commented_at')->nullable();
            $table->text('reply')->nullable();                  // cifrado: lo que contestó la persona
            $table->timestamp('replied_at')->nullable();
            $table->string('recheck', 8)->nullable();           // la persona pidió revisarla: asked | kept | removed
            $table->text('recheck_note')->nullable();           // cifrado: por qué
            $table->timestamp('recheck_at')->nullable();
            $table->char('rechecked_by', 26)->nullable();
            $table->timestamp('rechecked_at')->nullable();
            $table->char('excluded_by', 26)->nullable();        // «Esta nota no cuenta»
            $table->timestamp('excluded_at')->nullable();
            $table->index(['workspace_id', 'user_id', 'scored_at'], 'ai_scores_ws_user_scored_idx');
            $table->index(['workspace_id', 'recheck'], 'ai_scores_ws_recheck_idx');
            $table->index(['people_at', 'id'], 'ai_scores_people_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ai_conversation_scores', function (Blueprint $table) {
            foreach (['ai_scores_ws_user_scored_idx', 'ai_scores_ws_recheck_idx', 'ai_scores_people_idx'] as $index) {
                $table->dropIndex($index);
            }
            $table->dropColumn(['user_id', 'evidence_message_id', 'people_at', 'comment', 'commented_by', 'commented_at', 'reply', 'replied_at',
                'recheck', 'recheck_note', 'recheck_at', 'rechecked_by', 'rechecked_at', 'excluded_by', 'excluded_at']);
        });
    }
};
