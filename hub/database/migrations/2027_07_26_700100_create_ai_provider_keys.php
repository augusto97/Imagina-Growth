<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La IA con la clave del negocio (0.70.0, hub/CLAUDE.md §12): una clave por proveedor (Anthropic, OpenAI, Google Gemini
 * u OpenRouter) en `ai_provider_keys`, cifrada y sin volver nunca en la API; y `ai_usage.source` separa lo que paga la
 * plataforma (`platform`, cuenta para el tope del plan) de lo que paga el negocio con su clave (`own`, no cuenta).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_provider_keys', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('provider', 16);                 // anthropic | openai | gemini | openrouter
            $table->text('secret');                         // la clave, cifrada
            $table->string('hint', 8)->nullable();          // los últimos 4 caracteres, para reconocerla
            $table->json('models')->nullable();             // los modelos que la clave puede usar, leídos al conectarla
            $table->string('status', 8)->default('active'); // active | error
            $table->string('last_error', 400)->nullable();  // sin la clave ni datos de contactos
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'provider']);
        });

        Schema::table('ai_usage', function (Blueprint $table) {
            $table->string('source', 8)->default('platform')->after('model');
        });
        Schema::table('ai_usage', function (Blueprint $table) {
            $table->dropPrimary();
            $table->primary(['workspace_id', 'date', 'feature', 'model', 'source']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage', function (Blueprint $table) {
            $table->dropPrimary();
        });
        DB::table('ai_usage')->where('source', 'own')->delete();
        Schema::table('ai_usage', function (Blueprint $table) {
            $table->dropColumn('source');
            $table->primary(['workspace_id', 'date', 'feature', 'model']);
        });
        Schema::dropIfExists('ai_provider_keys');
    }
};
