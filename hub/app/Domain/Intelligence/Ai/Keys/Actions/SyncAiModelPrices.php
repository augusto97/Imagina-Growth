<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Actions;

use App\Domain\Intelligence\Ai\Keys\Support\AiPrices;
use App\Domain\Intelligence\Ai\Keys\Support\AiProviders;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trae la lista pública de precios de los modelos (0.71.0, `igr:ai:prices`, y «Actualizar precios» en Plataforma → IA)
 * y la guarda en `ai_model_prices`.
 *
 * La fuente es la lista pública de modelos de OpenRouter (`GET https://openrouter.ai/api/v1/models`, sin clave): cada
 * modelo trae `id` (`openai/gpt-…`, `google/gemini-…`, `anthropic/claude-…`) y `pricing` con `prompt`, `completion` e
 * `input_cache_read` en USD **por token** (texto). OpenRouter cobra lo mismo que el proveedor por cada modelo, así que
 * sirve de precio de lista para OpenAI y Gemini (**[verificar]** contra la página de precios de cada uno). Se guardan
 * por millón. Un precio negativo (variable) o que falta se salta.
 */
final class SyncAiModelPrices
{
    public const STATUS_KEY = 'igr:ai:prices:status';

    /** Si la lista trae menos que esto, algo salió mal: no se borra lo que había. */
    public const MIN_TO_PRUNE = 50;

    /**
     * @return array{ok: bool, count: int, error: string|null, at: string}
     */
    public function handle(): array
    {
        $url = trim((string) config('igr-ai.prices.url', ''));
        if ($url === '') {
            return $this->status(false, 0, __('La lista de precios de los modelos está apagada (IGR_AI_PRICES_URL vacía).'));
        }
        try {
            $response = Http::timeout(20)->connectTimeout(5)->acceptJson()->get($url);
        } catch (Throwable $e) {
            Log::warning('igr.ai.prices_failed', ['reason' => 'connection', 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return $this->status(false, 0, __('No se pudo consultar la lista de precios de los modelos.'));
        }
        if (! $response->successful() || ! is_array($response->json('data'))) {
            Log::warning('igr.ai.prices_failed', ['reason' => 'response', 'status' => $response->status()]);

            return $this->status(false, 0, __('La lista de precios de los modelos respondió con el código :status.', ['status' => $response->status()]));
        }
        $rows = self::rows((array) $response->json('data'));
        if ($rows === []) {
            return $this->status(false, 0, __('La lista de precios de los modelos llegó vacía.'));
        }
        $now = now();
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('ai_model_prices')->upsert(
                array_map(fn (array $r) => $r + ['source' => 'openrouter', 'synced_at' => $now], $chunk),
                ['provider', 'model'],
                ['input', 'output', 'cache_read', 'source', 'synced_at'],
            );
        }
        if (count($rows) >= self::MIN_TO_PRUNE) {
            DB::table('ai_model_prices')->where('synced_at', '<', $now)->delete();
        }

        return $this->status(true, count($rows), null);
    }

    /**
     * Las filas a guardar: cada modelo para OpenRouter con su id y, si es de OpenAI, Google o Anthropic, también para
     * ese proveedor con el nombre que usa su API.
     *
     * @param  array<mixed>  $data
     * @return list<array{provider: string, model: string, input: float, output: float, cache_read: float|null}>
     */
    public static function rows(array $data): array
    {
        $out = [];
        foreach ($data as $item) {
            if (! is_array($item) || ! is_string($item['id'] ?? null) || ! is_array($item['pricing'] ?? null)) {
                continue;
            }
            $id = trim($item['id']);
            $input = self::perMillion($item['pricing']['prompt'] ?? null);
            $output = self::perMillion($item['pricing']['completion'] ?? null);
            if ($id === '' || mb_strlen($id) > 160 || $input === null || $output === null) {
                continue;
            }
            $price = ['input' => $input, 'output' => $output, 'cache_read' => self::perMillion($item['pricing']['input_cache_read'] ?? null)];
            $out[AiProviders::OPENROUTER.':'.$id] = ['provider' => AiProviders::OPENROUTER, 'model' => $id] + $price;
            if (str_contains($id, ':')) {
                continue; // variantes de OpenRouter (`:free`, `:extended`): no existen en la API del proveedor.
            }
            foreach (AiPrices::CATALOG_PREFIX as $provider => $prefix) {
                if (str_starts_with($id, $prefix)) {
                    $model = substr($id, strlen($prefix));
                    if ($provider === AiProviders::ANTHROPIC) {
                        $model = str_replace('.', '-', $model); // `claude-sonnet-4.5` en OpenRouter es `claude-sonnet-4-5` en la API
                    }
                    $out[$provider.':'.$model] ??= ['provider' => $provider, 'model' => $model] + $price;
                }
            }
        }

        return array_values($out);
    }

    /** De USD por token (texto) a USD por millón, o null si no es un precio fijo. */
    private static function perMillion(mixed $value): ?float
    {
        if (! is_numeric($value) || (float) $value < 0) {
            return null;
        }
        $million = round((float) $value * 1_000_000, 6);

        return $million <= AiPrices::MAX_PRICE ? $million : null;
    }

    /** @return array{ok: bool, count: int, error: string|null, at: string} */
    private function status(bool $ok, int $count, ?string $error): array
    {
        $status = ['ok' => $ok, 'count' => $ok ? $count : (int) DB::table('ai_model_prices')->count(), 'error' => $error, 'at' => now()->toIso8601String()];
        Cache::forever(self::STATUS_KEY, $status);

        return $status;
    }
}
