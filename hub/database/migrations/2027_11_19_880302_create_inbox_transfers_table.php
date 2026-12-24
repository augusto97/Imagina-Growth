<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Pasar sus chats a otra persona» y «Repartir ahora» de la pestaña «Ahora» (0.88.0, docs/diseno/equipo-en-orden.md §5,
 * `Actions\TransferChats`): qué chats se pasan, en cuáles va y a quién quedó cada uno, para seguir por tandas donde iba y para
 * poder deshacer. Solo identificadores. Se borra a los 30 días (`igr:retention:purge`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_transfers', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('from_user_id', 26)->nullable();   // de quién son los chats; null: esperan sin dueño
            $table->char('team_id', 26)->nullable();        // la cola de ese equipo (solo sin dueño)
            $table->char('to_user_id', 26)->nullable();     // a quién; null: entre quienes están disponibles
            $table->string('status', 12);                   // running | done | failed | undoing | undone
            $table->json('conversation_ids');               // los que había al pedirlo, en orden
            $table->unsignedInteger('total');
            $table->unsignedInteger('position')->default(0); // cuántos se han revisado
            $table->json('moved');                          // {chat: [a quién quedó, su línea en la historia]}
            $table->unsignedInteger('moved_count')->default(0);
            $table->unsignedInteger('unplaced')->default(0); // los que nadie pudo tomar (nadie disponible o todos en el tope)
            $table->unsignedInteger('undone')->default(0);   // los que volvieron al deshacer
            $table->char('requested_by', 26);
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'created_at'], 'inbox_transfers_recent');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_transfers');
    }
};
