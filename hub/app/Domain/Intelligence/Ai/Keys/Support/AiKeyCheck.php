<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Support;

use App\Domain\Intelligence\Ai\Support\AiConnectionTest;
use App\Domain\Intelligence\Ai\Support\AiModels;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Revisa la clave de un negocio con su proveedor antes de guardarla y lee qué modelos puede usar (0.70.0):
 *
 * - Anthropic: una pregunta mínima al modelo más barato del catálogo («Probar la IA» con esa clave; cuesta una fracción
 *   de centavo en su cuenta). Los modelos son los del catálogo de la plataforma.
 * - OpenAI y Google Gemini: `GET {base}/models` con la clave (no cuesta).
 * - OpenRouter: `GET {base}/key` con la clave (la lista de modelos es pública) y después `GET {base}/models`.
 *
 * De la lista se quitan los modelos que no conversan (embeddings, audio, imágenes, video, moderación).
 */
final class AiKeyCheck
{
    public const TIMEOUT = 20;

    /** Lo que, en el nombre de un modelo, dice que no sirve para conversar ni redactar. */
    private const NOT_CHAT = ['embed', 'tts', 'whisper', 'dall-e', 'davinci', 'babbage', 'moderation', 'transcribe', 'audio', 'realtime',
        'image', 'imagen', 'veo', 'sora', 'aqa', 'search', 'live', 'computer-use', 'speech', 'lyria'];

    public function __construct(private readonly AiConnectionTest $test) {}

    /**
     * @return array{ok: bool, code: string|null, message: string, models: list<string>, detail: string|null}
     */
    public function check(string $provider, #[SensitiveParameter] string $key): array
    {
        $key = trim($key);
        if ($key === '') {
            return self::fail($provider, 'no_key');
        }
        if ($provider === AiProviders::ANTHROPIC) {
            $model = self::cheapestClaude();
            $result = $this->test->run($model, null, $key);
            if ($result['ok'] || ($result['reason'] ?? null) === 'refusal') {
                return ['ok' => true, 'code' => null, 'message' => AiKeyMessages::for($provider, 'refusal'), 'models' => AiModels::ids(), 'detail' => null];
            }

            return self::fail($provider, (string) ($result['reason'] ?? 'other'), $model, isset($result['detail']) ? (string) $result['detail'] : null);
        }
        if (! AiProviders::chat($provider)) {
            return self::fail($provider, 'other');
        }
        $base = AiProviders::baseUrl($provider);
        try {
            if ($provider === AiProviders::OPENROUTER) {
                $who = Http::withToken($key)->acceptJson()->timeout(self::TIMEOUT)->get($base.'/key');
                if (! $who->successful()) {
                    return self::fail($provider, ChatError::code($who->status(), (string) $who->body()), null, ChatError::detail($who->status(), (string) $who->body(), $key));
                }
            }
            $list = Http::withToken($key)->acceptJson()->timeout(self::TIMEOUT)->get($base.'/models');
        } catch (ConnectionException) {
            return self::fail($provider, 'network');
        }
        if (! $list->successful()) {
            return self::fail($provider, ChatError::code($list->status(), (string) $list->body()), null, ChatError::detail($list->status(), (string) $list->body(), $key));
        }
        $models = self::models($list->json('data'));
        if ($models === []) {
            return self::fail($provider, 'model');
        }

        return ['ok' => true, 'code' => null, 'message' => AiKeyMessages::for($provider, 'refusal'), 'models' => $models, 'detail' => null];
    }

    /**
     * Los ids de la lista del proveedor, sin el prefijo `models/` de Gemini, solo los que conversan, en orden y con tope.
     *
     * @return list<string>
     */
    public static function models(mixed $data): array
    {
        $ids = [];
        foreach (is_array($data) ? $data : [] as $row) {
            $id = is_array($row) && is_string($row['id'] ?? null) ? trim($row['id']) : '';
            $id = str_starts_with($id, 'models/') ? substr($id, 7) : $id;
            if ($id === '' || preg_match(AiRouting::MODEL_PATTERN, $id) !== 1) {
                continue;
            }
            $lower = mb_strtolower($id);
            foreach (self::NOT_CHAT as $word) {
                if (str_contains($lower, $word)) {
                    continue 2;
                }
            }
            $ids[$id] = true;
        }
        $ids = array_keys($ids);
        sort($ids, SORT_NATURAL | SORT_FLAG_CASE);

        return array_slice(array_map('strval', $ids), 0, AiProviders::MAX_MODELS);
    }

    /** El modelo de Claude con la entrada más barata (para que la prueba cueste lo mínimo). */
    private static function cheapestClaude(): string
    {
        $best = null;
        $price = INF;
        foreach (AiModels::ids() as $id) {
            $input = (float) config("igr-ai.pricing.{$id}.input", INF);
            if ($input < $price) {
                [$best, $price] = [$id, $input];
            }
        }

        return $best ?? 'claude-haiku-5-5';
    }

    /** @return array{ok: false, code: string, message: string, models: list<string>, detail: string|null} */
    private static function fail(string $provider, string $code, ?string $model = null, ?string $detail = null): array
    {
        return ['ok' => false, 'code' => $code, 'message' => AiKeyMessages::for($provider, $code, $model), 'models' => [], 'detail' => $detail];
    }
}
