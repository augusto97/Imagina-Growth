<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Equipos y reparto de chats (0.39.0, modulos.md M11): grupos de personas de la bandeja (Ventas, Soporte, Cobranza…) a
 * los que las reglas del reparto o una persona pasan un chat.
 *
 * `inbox_teams` (`itm_`): el nombre, quiénes lo forman (`member_ids`, IDs de usuarios; quien deja el espacio de trabajo o
 * ya no atiende la bandeja se ignora al repartir) y cómo reparte (`method`: `round_robin` por turnos o `least_busy` a
 * quien tiene menos chats abiertos).
 *
 * `conversations.team_id`: el equipo del chat. Un chat del equipo sin dueño queda en la cola de ese equipo: lo ven sus
 * miembros aunque su rol solo vea los chats suyos, y lo toman desde «Sin asignar».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_teams', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('name', 60);
            $table->json('member_ids');                    // IDs de usuarios
            $table->string('method', 12)->default('round_robin'); // round_robin | least_busy
            $table->timestamps();
            $table->index(['workspace_id', 'name']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->char('team_id', 26)->nullable()->after('assignee_id');
            $table->index(['workspace_id', 'team_id', 'assignee_id'], 'conversations_team_queue_index');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_team_queue_index');
            $table->dropColumn('team_id');
        });
        Schema::dropIfExists('inbox_teams');
    }
};
