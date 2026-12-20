<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Consumo de la IA por proveedor y lista de precios (0.71.0, inteligencia.md §6.1, modulos.md M21):
 *
 * - `ai_usage.provider` dice con qué proveedor fue cada llamada (`anthropic`, `openai`, `gemini` u `openrouter`): lo de la
 *   plataforma siempre es `anthropic`; lo de la clave del negocio puede ser cualquiera. Entra en la llave primaria.
 * - `ai_model_prices` es la lista pública de precios por millón de tokens (USD) de los modelos que no tienen precio en
 *   `igr-ai.pricing`, leída de la lista pública de modelos de OpenRouter (`igr:ai:prices`). No es de ningún espacio de
 *   trabajo: es un dato de referencia, como `fx_rates`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_usage', function (Blueprint $table) {
            $table->string('provider', 16)->default('anthropic')->after('source');
        });
        // Lo que ya había con la clave del negocio (desde la 0.70.0): el proveedor sale del nombre del modelo.
        DB::table('ai_usage')->where('source', 'own')->where('model', 'like', 'gemini%')->update(['provider' => 'gemini']);
        DB::table('ai_usage')->where('source', 'own')->where('model', 'like', '%/%')->update(['provider' => 'openrouter']);
        DB::table('ai_usage')->where('source', 'own')->where('model', 'not like', 'claude%')->where('model', 'not like', 'gemini%')
            ->where('model', 'not like', '%/%')->update(['provider' => 'openai']);
        Schema::table('ai_usage', function (Blueprint $table) {
            $table->dropPrimary();
            $table->primary(['workspace_id', 'date', 'feature', 'model', 'source', 'provider']);
        });

        Schema::create('ai_model_prices', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 16);                         // anthropic | openai | gemini | openrouter
            $table->string('model', 160);
            $table->decimal('input', 14, 6);                       // USD por millón de tokens de entrada
            $table->decimal('output', 14, 6);                      // USD por millón de tokens de salida
            $table->decimal('cache_read', 14, 6)->nullable();      // USD por millón de tokens leídos de la caché
            $table->string('source', 16)->default('openrouter');
            $table->timestamp('synced_at')->nullable();
            $table->unique(['provider', 'model']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_model_prices');
        Schema::table('ai_usage', function (Blueprint $table) {
            $table->dropPrimary();
        });
        // Dos proveedores del mismo modelo el mismo día se juntan (pasa poco: los nombres casi nunca coinciden).
        $dupes = DB::table('ai_usage')->selectRaw('workspace_id, date, feature, model, source, COUNT(*) AS n')
            ->groupBy('workspace_id', 'date', 'feature', 'model', 'source')->having('n', '>', 1)->get();
        foreach ($dupes as $d) {
            DB::table('ai_usage')->where(['workspace_id' => $d->workspace_id, 'date' => $d->date, 'feature' => $d->feature, 'model' => $d->model, 'source' => $d->source])
                ->where('provider', '!=', 'anthropic')->delete();
        }
        Schema::table('ai_usage', function (Blueprint $table) {
            $table->dropColumn('provider');
            $table->primary(['workspace_id', 'date', 'feature', 'model', 'source']);
        });
    }
};
