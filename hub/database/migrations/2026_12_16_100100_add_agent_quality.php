<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.18.0 «Calidad medible» (inteligencia.md §6.14, modulos.md M11).
 *
 * - `ai_agent_settings.quality`: calificar cada chat (prendido de fábrica), probar siempre antes de publicar y el tope
 *   mensual de chats calificados (vacío: el del plan o `igr-ai.quality.monthly_scores`).
 * - `ai_agent_versions.source` y `restored_from`: si la versión salió de publicar, de «Volver a esta versión» o de
 *   «Deshacer», y desde cuál.
 * - `ai_agent_test_cases` (`atc_`): casos de prueba del agente (lo que escribe el cliente, la situación, las frases de
 *   éxito en palabras y lo que se puede verificar: si pasa el chat, qué procedimiento abre, qué herramientas usa).
 * - `ai_agent_test_runs` (`atr_`) y `ai_agent_test_results` (`atx_`): cada corrida contra el borrador, lo publicado o los
 *   dos («Probar antes de publicar»), con el resultado de cada caso, la conversación simulada y el veredicto del juez.
 * - `ai_conversation_topics` (`act_`) y `ai_conversation_scores` (`acs_`): la nota de 1 a 5 de cada chat atendido con su
 *   motivo, si se resolvió y quién, el sentimiento, el tema, el mensaje donde se torció y el resultado (de los datos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('quality')->nullable()->after('learning');
        });

        Schema::table('ai_agent_versions', function (Blueprint $table) {
            $table->string('source', 10)->default('publish')->after('changes');   // publish | restore | undo
            $table->unsignedInteger('restored_from')->nullable()->after('source'); // la versión a la que se volvió
        });

        Schema::create('ai_agent_test_cases', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('name', 120);
            $table->text('messages');                         // lo que escribe el cliente, uno o varios mensajes (cifrado)
            $table->text('criteria');                         // frases de éxito «Debe…» / «No debe…» (cifrado)
            $table->json('situation')->nullable();            // horario, canal, cliente nuevo o de antes, llega de un anuncio
            $table->json('expect')->nullable();               // {handoff: true|false|null, procedure: clave|null, tools: []}
            $table->string('status', 10);                     // active | off | suggested
            $table->string('origin', 10);                     // own | chat | sandbox | ai
            $table->char('source_conversation_id', 26)->nullable(); // el chat real del que salió (se borra con el contacto)
            $table->string('last_result', 10)->nullable();    // pass | fail | error
            $table->timestamp('last_run_at')->nullable();
            $table->char('created_by', 26)->nullable();
            $table->char('updated_by', 26)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status']);
            $table->index('source_conversation_id');
        });

        Schema::create('ai_agent_test_runs', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('target', 10);                     // draft | published | compare
            $table->string('purpose', 16)->default('manual'); // manual | before_publish
            $table->string('status', 10);                     // queued | running | done | failed
            $table->json('case_ids');
            $table->unsignedSmallInteger('cases_total')->default(0);
            $table->unsignedSmallInteger('passed')->default(0);
            $table->unsignedSmallInteger('failed')->default(0);
            $table->unsignedSmallInteger('errors')->default(0);
            $table->unsignedSmallInteger('regressions')->default(0); // pasaba con lo publicado y falla con el borrador
            $table->unsignedInteger('version_number')->nullable();   // lo publicado cuando corrió
            $table->unsignedSmallInteger('draft_changes')->default(0);
            $table->decimal('cost_usd', 10, 6)->nullable();
            $table->char('started_by', 26)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'created_at']);
        });

        Schema::create('ai_agent_test_results', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('run_id', 26);
            $table->char('case_id', 26);
            $table->string('target', 10);                     // draft | published
            $table->string('status', 10);                     // pass | fail | error
            $table->longText('transcript')->nullable();       // la conversación simulada (cifrada)
            $table->longText('verdicts')->nullable();         // cada frase: pasa o no y por qué (cifrado)
            $table->json('checks')->nullable();               // lo que se verifica sin IA: traspaso, procedimiento, herramientas, cifras
            $table->json('summary')->nullable();              // procedimientos que abrió, herramientas, si pasó el chat
            $table->string('error', 64)->nullable();
            $table->decimal('cost_usd', 10, 6)->nullable();
            $table->timestamps();
            $table->index(['run_id', 'case_id']);
            $table->index(['workspace_id', 'case_id']);
        });

        Schema::create('ai_conversation_topics', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('name', 80);
            $table->string('slug', 80);                       // para reconocer el mismo tema escrito parecido
            $table->char('merged_into_id', 26)->nullable();   // se unió a otro
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'slug']);
            $table->index(['workspace_id', 'last_seen_at']);
        });

        Schema::create('ai_conversation_scores', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('conversation_id', 26);
            $table->char('contact_id', 26)->nullable();
            $table->boolean('latest')->default(true);         // la más nueva del chat (la de la bandeja)
            $table->unsignedTinyInteger('score');             // 1 a 5
            $table->text('reason')->nullable();               // el motivo en una línea (cifrado)
            $table->string('resolution', 12);                 // ai | team | unresolved
            $table->string('sentiment', 10);                  // positive | neutral | negative
            $table->char('topic_id', 26)->nullable();
            $table->char('flagged_message_id', 26)->nullable(); // el mensaje donde se torció
            $table->string('outcome', 10)->nullable();        // sale | booking | lead (de los datos, no de la IA)
            $table->decimal('outcome_value_ws', 14, 2)->nullable();
            $table->boolean('ai_involved')->default(false);   // la IA respondió en ese tramo
            $table->unsignedSmallInteger('messages')->default(0);
            $table->timestamp('window_from')->nullable();     // el tramo del chat que se calificó
            $table->timestamp('window_until')->nullable();
            $table->string('source', 10)->default('ai');      // ai (la IA lo calificó)
            $table->string('review_status', 12)->nullable();  // pending | taught | procedure | test_case | dismissed («Experiencia»)
            $table->char('reviewed_by', 26)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('scored_at');
            $table->timestamps();
            $table->index(['workspace_id', 'scored_at']);
            $table->index(['conversation_id', 'latest']);
            $table->index(['workspace_id', 'topic_id', 'scored_at']);
            $table->index(['workspace_id', 'review_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_conversation_scores');
        Schema::dropIfExists('ai_conversation_topics');
        Schema::dropIfExists('ai_agent_test_results');
        Schema::dropIfExists('ai_agent_test_runs');
        Schema::dropIfExists('ai_agent_test_cases');
        Schema::table('ai_agent_versions', function (Blueprint $table) {
            $table->dropColumn(['source', 'restored_from']);
        });
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn('quality');
        });
    }
};
