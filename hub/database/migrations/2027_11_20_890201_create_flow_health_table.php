<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El estado de cada automatización (0.89.0, docs/diseno/se-mantiene-solo.md §3; modelo-de-datos.md §5).
 *
 * - `flow_health`: una fila por automatización activa con lo que encontró la última revisión (`igr:flows:health`): el estado, por qué, desde
 *   cuándo no entra nadie y cuándo se avisó. `facts` son cifras y nombres de cosas del negocio, nunca datos de personas. `shared_key` une a
 *   las que pararon por lo mismo (el sitio, la tienda, el negocio entero): se avisan juntas, con el mismo `notice_id`. `normal_since`: alguien
 *   dijo «Es normal» en esa pausa. `alarm`: se rompió su ritmo, hay que avisar; sin él, solo se ve en la lista.
 * - `flows.resumed_at`: la última vez que se encendió. `activated_at` es la primera y no cambia al reactivar, así que una automatización
 *   recién vuelta a encender parecía llevar meses sin que entrara nadie.
 * - Dos índices de `flow_runs`: la lista de automatizaciones y esta revisión cuentan las entradas y las salidas de los últimos días. Con un
 *   año de datos la base recorría la tabla entera dos veces cada vez que se abría la lista.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flow_health', function (Blueprint $table) {
            $table->char('flow_id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('state', 10);
            $table->string('cause', 24)->nullable();
            $table->json('facts')->nullable();
            $table->string('shared_key', 60)->nullable();
            $table->boolean('alarm')->default(false);
            $table->timestamp('since')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('noticed_at')->nullable();
            $table->char('notice_id', 26)->nullable();
            $table->timestamp('normal_since')->nullable();
            $table->char('normal_by', 26)->nullable();
            $table->index(['workspace_id', 'state']);
        });
        Schema::table('flows', fn (Blueprint $table) => $table->timestamp('resumed_at')->nullable()->after('activated_at'));
        Schema::table('flow_runs', function (Blueprint $table) {
            $table->index(['workspace_id', 'flow_id', 'started_at'], 'flow_runs_ws_flow_started');
            $table->index(['workspace_id', 'ended_at'], 'flow_runs_ws_ended');
        });

        // Las que ya estaban encendidas: la última activación que quedó en el registro o, sin registro, la primera.
        DB::table('flows')->whereNotNull('activated_at')->orderBy('id')->select(['id', 'workspace_id', 'activated_at'])->chunkById(200, function ($flows): void {
            foreach ($flows as $flow) {
                $last = DB::table('audit_logs')->where('workspace_id', $flow->workspace_id)->where('action', 'flow.activated')->where('subject_id', $flow->id)->max('created_at');
                DB::table('flows')->where('id', $flow->id)->update(['resumed_at' => max((string) ($last ?? ''), (string) $flow->activated_at)]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('flow_runs', function (Blueprint $table) {
            $table->dropIndex('flow_runs_ws_flow_started');
            $table->dropIndex('flow_runs_ws_ended');
        });
        Schema::table('flows', fn (Blueprint $table) => $table->dropColumn('resumed_at'));
        Schema::dropIfExists('flow_health');
    }
};
