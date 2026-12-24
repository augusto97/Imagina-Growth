<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Un cliente nunca sabe de otro (0.94.0, docs/diseno/para-la-agencia.md): al recibir una estrategia, un agente o un kit de la agencia, su registro
 * de actividad guardaba el nombre del cliente de donde salió. La entrada se queda (qué recibió y cuándo); ese nombre, no.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('audit_logs')->whereIn('action', ['agency.strategy_received', 'agent.config_imported'])->whereNotNull('workspace_id')->whereNotNull('changes')
            ->update(['changes' => DB::raw("JSON_REMOVE(changes, '$.from')")]);
        DB::table('audit_logs')->where('action', 'agency.kit_applied')->whereNotNull('workspace_id')->whereNotNull('changes')
            ->update(['changes' => DB::raw("JSON_REMOVE(changes, '$.kit', '$.subject_name')"), 'subject_type' => null, 'subject_id' => null]);
    }

    public function down(): void
    {
        // Lo que se quitó no vuelve: era de otro cliente.
    }
};
