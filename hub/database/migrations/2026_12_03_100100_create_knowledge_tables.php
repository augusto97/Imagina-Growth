<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Base de conocimiento del agente (0.5.0, modelo-de-datos.md §14): la ficha del negocio en `ai_agent_settings.profile`
 * (siempre en el system del agente, en caché) y la biblioteca (fuentes, trozos con índice FULLTEXT y preguntas sin
 * responder). Las políticas de antes pasan a la ficha sin perder nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('profile')->nullable()->after('policies');
        });
        foreach (DB::table('ai_agent_settings')->whereNotNull('policies')->get(['workspace_id', 'policies']) as $row) {
            $policies = json_decode((string) $row->policies, true);
            $profile = [];
            foreach (['shipping', 'returns', 'payment_methods', 'hours', 'other'] as $key) {
                $text = is_array($policies) ? trim((string) ($policies[$key] ?? '')) : '';
                if ($text !== '') {
                    $profile[$key] = $text;
                }
            }
            if ($profile !== []) {
                DB::table('ai_agent_settings')->where('workspace_id', $row->workspace_id)->update(['profile' => json_encode($profile, JSON_UNESCAPED_UNICODE)]);
            }
        }

        Schema::create('knowledge_sources', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('kind', 8);                       // faq | text | file | web
            $table->string('title', 200);
            $table->string('status', 12)->default('processing'); // processing | ready | failed
            $table->string('error', 300)->nullable();         // el motivo en palabras
            $table->string('url', 1000)->nullable();          // web
            $table->string('file_path', 300)->nullable();     // archivo, disco privado
            $table->string('file_name', 200)->nullable();
            $table->string('mime', 120)->nullable();
            $table->unsignedInteger('bytes')->default(0);     // lo que ocupa (archivo o texto)
            $table->text('question')->nullable();             // faq
            $table->mediumText('body')->nullable();           // faq (respuesta) y texto
            $table->char('content_hash', 40)->nullable();
            $table->unsignedInteger('chunks_count')->default(0);
            $table->unsignedInteger('words')->default(0);
            $table->timestamp('synced_at')->nullable();
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status']);
            $table->index(['workspace_id', 'kind']);
        });

        Schema::create('knowledge_chunks', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->char('source_id', 26);
            $table->unsignedSmallInteger('position');
            $table->string('heading', 255)->nullable();
            $table->text('text');
            $table->text('search_text');                      // normalizado: minúsculas, sin tildes, plurales recortados
            $table->unsignedSmallInteger('tokens')->default(0);
            $table->timestamps();
            $table->index(['workspace_id', 'source_id']);
            $table->fullText('search_text');
        });

        Schema::create('knowledge_gaps', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->text('question');                         // cifrada, sin correos ni teléfonos (PiiScrubber)
            $table->char('question_hash', 40);                // sha1 del texto normalizado (une las repetidas)
            $table->unsignedInteger('times')->default(1);
            $table->timestamp('last_asked_at');
            $table->string('status', 10)->default('open');    // open | answered | dismissed
            $table->char('source_id', 26)->nullable();        // la pregunta y respuesta que la resolvió
            $table->timestamps();
            $table->unique(['workspace_id', 'question_hash']);
            $table->index(['workspace_id', 'status', 'last_asked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_gaps');
        Schema::dropIfExists('knowledge_chunks');
        Schema::dropIfExists('knowledge_sources');
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn('profile');
        });
    }
};
