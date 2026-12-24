<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Corregir a la IA sin salir del chat (0.87.0, inteligencia.md §6.25). La corrección es un mensaje de «Entrenar»:
 * - `undo` (cifrado): cómo estaba cada parte antes de aplicarla y cómo quedó, para «Deshacer» (`UndoKnowledgeChanges`).
 * - `undone_by` y `undone_at`: quién la deshizo y cuándo.
 * - `test_case_id` y `test_run_id`: la prueba que se guardó y la corrida que comprobó que nada empeoró.
 * - `ai_agent_test_runs.baseline`: cómo salió cada prueba la última vez, tomado al empezar: así se sabe cuál empeoró.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_training_messages', function (Blueprint $table) {
            $table->mediumText('undo')->nullable()->after('versions');
            $table->char('test_case_id', 26)->nullable()->after('proposal_id');
            $table->char('test_run_id', 26)->nullable()->after('test_case_id');
            $table->char('undone_by', 26)->nullable()->after('resolved_at');
            $table->timestamp('undone_at')->nullable()->after('undone_by');
        });
        Schema::table('ai_agent_test_runs', function (Blueprint $table) {
            $table->json('baseline')->nullable()->after('case_ids');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_test_runs', function (Blueprint $table) {
            $table->dropColumn('baseline');
        });
        Schema::table('ai_agent_training_messages', function (Blueprint $table) {
            $table->dropColumn(['undo', 'test_case_id', 'test_run_id', 'undone_by', 'undone_at']);
        });
    }
};
