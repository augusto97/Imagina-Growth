<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Domain\Knowledge\Contracts\TextEmbedder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Vectores del servicio de ML local (`hub/ml`, `POST /v1/embed`, el mismo `IGR_ML_URL` e `IGR_ML_TOKEN` de las
 * predicciones). Si no responde o el modelo todavía carga, lo recuerda un minuto (`igr-knowledge:embed-down`) para no
 * frenar cada búsqueda del agente esperando al servicio: en ese tiempo, el agente busca solo por palabras.
 */
final class MlTextEmbedder implements TextEmbedder
{
    private const DOWN_KEY = 'igr-knowledge:embed-down';

    private const DOWN_SECONDS = 60;

    public function enabled(): bool
    {
        return (bool) config('igr-ai.knowledge.semantic', true)
            && (string) config('igr-predictions.ml.url') !== '' && (string) config('igr-predictions.ml.token') !== '';
    }

    public function model(): string
    {
        return (string) config('igr-ai.knowledge.embedding_model', 'sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2');
    }

    public function embed(array $texts, string $kind = 'passage', ?float $timeout = null): ?array
    {
        if (! $this->enabled() || $texts === [] || Cache::has(self::DOWN_KEY)) {
            return null;
        }
        $timeout ??= $kind === 'query' ? (float) config('igr-ai.knowledge.embed_query_timeout', 3) : 60.0;
        try {
            $response = Http::timeout(max(1, (int) ceil($timeout)))->connectTimeout(2)->acceptJson()
                ->withHeaders(['X-IGR-ML-Token' => (string) config('igr-predictions.ml.token')])
                ->post($this->url('/v1/embed'), ['texts' => array_values($texts), 'kind' => $kind]);
        } catch (ConnectionException) {
            Cache::put(self::DOWN_KEY, 'down', self::DOWN_SECONDS);

            return null;
        }
        if ($response->status() === 503) {
            // El modelo carga (la primera vez se descarga): se vuelve a intentar en un minuto.
            Cache::put(self::DOWN_KEY, (string) ($response->json('detail.status') ?? 'loading'), self::DOWN_SECONDS);

            return null;
        }
        $vectors = $response->json('vectors');
        if (! $response->successful() || ! is_array($vectors) || count($vectors) !== count($texts) || $response->json('model') !== $this->model()) {
            Log::warning('igr.knowledge.embed_invalid', ['status' => $response->status(), 'model' => $response->json('model')]);

            return null;
        }

        /** @var list<list<float>> $out */
        $out = array_values(array_map(fn ($v) => array_values(array_map('floatval', (array) $v)), $vectors));

        return $out;
    }

    public function recentlyDown(): bool
    {
        return Cache::has(self::DOWN_KEY);
    }

    public function status(): array
    {
        if (! $this->enabled()) {
            return ['state' => 'off', 'error' => null];
        }
        try {
            $response = Http::timeout(3)->connectTimeout(2)->acceptJson()
                ->withHeaders(['X-IGR-ML-Token' => (string) config('igr-predictions.ml.token')])->get($this->url('/v1/embed/status'));
        } catch (Throwable) {
            return ['state' => 'down', 'error' => null];
        }
        if (! $response->successful()) {
            return ['state' => 'down', 'error' => 'HTTP '.$response->status()];
        }
        $state = (string) ($response->json('status') ?? 'down');
        // El servicio carga el modelo con el primer pedido: «idle» es que nadie lo pidió todavía.
        $state = match ($state) {
            'ready', 'loading', 'failed' => $state,
            'idle' => 'loading',
            default => 'down',
        };
        $error = $response->json('error');

        return ['state' => $state, 'error' => is_string($error) ? mb_substr($error, 0, 300) : null];
    }

    private function url(string $path): string
    {
        return rtrim((string) config('igr-predictions.ml.url'), '/').$path;
    }
}
