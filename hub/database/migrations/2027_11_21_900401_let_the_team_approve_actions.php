<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Le pregunta a tu equipo» antes de hacer algo (0.90.0, docs/diseno/conexiones-abiertas.md §5). Pedir permiso es otra forma de
 * preguntarle al equipo: la misma tabla, el mismo plazo y el mismo aviso.
 *
 * - `kind`: `question` (un dato que no sabe) o `approval` (algo que quiere hacer).
 * - `proposal`: lo que quiere hacer con sus datos, cifrado. «Hacerlo» usa esto, no lo que la IA vuelva a escribir.
 * - `run_id`: la ejecución, desde que alguien la autoriza.
 *
 * En las ejecuciones, `decided_by` es la persona del equipo que la autorizó o dijo que no, y `action_id` queda vacío en lo que el
 * agente ya sabía hacer (un cupón, un cobro, una cita): no son acciones que cree el negocio y se reconocen por `action_key`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_team_questions', function (Blueprint $table) {
            $table->string('kind', 10)->default('question')->after('turn_id');
            $table->mediumText('proposal')->nullable()->after('options');
            $table->char('run_id', 26)->nullable()->after('answered_at');
        });
        Schema::table('ai_agent_action_runs', function (Blueprint $table) {
            $table->char('action_id', 26)->nullable()->change();
            $table->char('decided_by', 26)->nullable()->after('confirmation_message_id');
        });
    }

    public function down(): void
    {
        DB::table('ai_agent_action_runs')->whereNull('action_id')->delete();
        Schema::table('ai_agent_action_runs', function (Blueprint $table) {
            $table->dropColumn('decided_by');
            $table->char('action_id', 26)->nullable(false)->change();
        });
        DB::table('ai_team_questions')->where('kind', 'approval')->delete();
        Schema::table('ai_team_questions', function (Blueprint $table) {
            $table->dropColumn(['kind', 'proposal', 'run_id']);
        });
    }
};
