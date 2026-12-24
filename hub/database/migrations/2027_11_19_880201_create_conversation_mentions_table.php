<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nombrar a un compañero con «@» en una nota interna (0.88.0, docs/diseno/equipo-en-orden.md §3): una fila por nota y persona. Mientras
 * no venza (`expires_at`, 30 días), esa persona puede abrir **ese** chat aunque no sea suyo (`Inbox\Support\ChatAccess`). Quien sale del
 * equipo o deja de atender la bandeja las pierde todas en el momento (se vencen, no se borran: no revive si vuelve).
 *
 * El nombre tal como quedó escrito va en la nota (`conversation_notes.mentions`): así sigue resaltado aunque la persona se cambie el
 * nombre o ya no esté.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_mentions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('conversation_id', 26);
            $table->char('note_id', 26);
            $table->char('user_id', 26);                    // a quién
            $table->char('mentioned_by', 26)->nullable();   // quién escribió la nota
            $table->char('team_id', 26)->nullable();        // si le llegó porque nombraron a su equipo
            $table->timestamp('seen_at')->nullable();       // cuándo abrió el chat después de que lo nombraran
            $table->timestamp('expires_at')->nullable();    // hasta cuándo puede abrirlo por esto
            $table->timestamps();
            $table->unique(['note_id', 'user_id'], 'conversation_mentions_person');
            $table->index(['workspace_id', 'user_id', 'expires_at'], 'conversation_mentions_active');
            $table->index('conversation_id', 'conversation_mentions_chat');
        });

        Schema::table('conversation_notes', function (Blueprint $table) {
            $table->json('mentions')->nullable();           // [{label, user}|{label, team}]: a quién nombra, como quedó escrito
        });
    }

    public function down(): void
    {
        Schema::table('conversation_notes', fn (Blueprint $table) => $table->dropColumn('mentions'));
        Schema::dropIfExists('conversation_mentions');
    }
};
