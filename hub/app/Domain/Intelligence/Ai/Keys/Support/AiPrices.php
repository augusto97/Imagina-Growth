<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Support;

use App\Domain\Intelligence\Ai\Support\AiModels;
use Illuminate\Support\Facades\DB;

/**
 * **El** precio de un modelo (0.71.0, inteligencia.md §6.1, modulos.md M21), en USD por millón de tokens, para saber
 * cuánto va del mes con la clave del negocio y para la calculadora de Ajustes → IA.
 *
 * En orden:
 * 1. El precio que escribió el negocio para ese modelo (`settings.ai.prices`, solo OpenAI y Gemini: `ESTIMATED`).
 * 2. Claude: `igr-ai.pricing` (el mismo con el que se calcula lo de la plataforma).
 * 3. La lista pública (`ai_model_prices`, `igr:ai:prices`, de la lista de modelos de OpenRouter): `openai/…` para
 *    OpenAI, `google/…` para Gemini, `anthropic/…` para los Claude que no están en la configuración y el id tal cual
 *    para OpenRouter. Un modelo con fecha al final (`gpt-4o-2024-08-06`, `claude-…-20250929`) busca también sin ella.
 *
 * OpenRouter dice el costo real de cada llamada (`usage.cost`) y Claude se calcula con su precio de lista: solo OpenAI y
 * Gemini quedan **estimados** con la lista o con el precio del negocio. Sin precio, el costo queda en 0 y se dice.
 */
final class AiPrices
{
    /** Donde se guardan los precios propios del negocio. */
    public const SETTING = 'ai.prices';

    /** Proveedores cuyo costo se estima (la plataforma no ve la factura y su API no dice cuánto costó). */
    public const ESTIMATED = [AiProviders::OPENAI, AiProviders::GEMINI];

    /** Cuántos precios propios guarda un negocio. */
    public const MAX_OWN = 40;

    /** Tope de un precio por millón de tokens (USD), para no guardar un error de dedo. */
    public const MAX_PRICE = 1000.0;

    /** El prefijo de cada proveedor en la lista de OpenRouter. */
    public const CATALOG_PREFIX = [AiProviders::OPENAI => 'openai/', AiProviders::GEMINI => 'google/', AiProviders::ANTHROPIC => 'anthropic/'];

    public static function key(string $provider, string $model): string
    {
        return $provider.':'.$model;
    }

    /** Si el costo de ese proveedor es un estimado (no lo dice la llamada ni es el precio de la plataforma). */
    public static function estimated(string $provider): bool
    {
        return in_array($provider, self::ESTIMATED, true);
    }

    /**
     * Los precios propios guardados, limpios.
     *
     * @param  array<string, mixed>|null  $settings  `workspaces.settings`
     * @return array<string, array{input: float, output: float, cache_read: float|null}>
     */
    public static function own(?array $settings): array
    {
        $raw = data_get($settings ?? [], self::SETTING);
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $key => $price) {
            if (! is_string($key) || ! is_array($price)) {
                continue;
            }
            [$provider] = explode(':', $key, 2) + [1 => ''];
            $clean = self::clean($price);
            if ($clean !== null && self::estimated($provider) && str_contains($key, ':')) {
                $out[$key] = $clean;
            }
        }

        return $out;
    }

    /**
     * Un precio válido o null.
     *
     * @param  array<mixed>  $price
     * @return array{input: float, output: float, cache_read: float|null}|null
     */
    public static function clean(array $price): ?array
    {
        $input = $price['input'] ?? null;
        $output = $price['output'] ?? null;
        $cache = $price['cache_read'] ?? null;
        if (! is_numeric($input) || ! is_numeric($output) || (float) $input < 0 || (float) $output < 0
            || (float) $input > self::MAX_PRICE || (float) $output > self::MAX_PRICE) {
            return null;
        }
        if ($cache !== null && (! is_numeric($cache) || (float) $cache < 0 || (float) $cache > self::MAX_PRICE)) {
            return null;
        }

        return ['input' => round((float) $input, 6), 'output' => round((float) $output, 6), 'cache_read' => $cache === null ? null : round((float) $cache, 6)];
    }

    /**
     * El precio que rige para ese modelo y de dónde sale (`yours`, `platform` o `list`), o null si no se conoce.
     *
     * @param  array<string, mixed>|null  $settings  `workspaces.settings` del negocio (para su precio propio)
     * @return array{input: float, output: float, cache_read: float|null, source: string}|null
     */
    public static function for(string $provider, string $model, ?array $settings = null): ?array
    {
        $own = self::own($settings)[self::key($provider, $model)] ?? null;
        if ($own !== null) {
            return $own + ['source' => 'yours'];
        }

        return self::list($provider, $model);
    }

    /**
     * El precio de lista (sin el del negocio).
     *
     * @return array{input: float, output: float, cache_read: float|null, source: string}|null
     */
    public static function list(string $provider, string $model): ?array
    {
        if ($provider === AiProviders::ANTHROPIC && in_array($model, AiModels::ids(), true)) {
            $p = (array) config("igr-ai.pricing.{$model}", []);
            if (isset($p['input'], $p['output'])) {
                return ['input' => (float) $p['input'], 'output' => (float) $p['output'], 'cache_read' => isset($p['cache_read']) ? (float) $p['cache_read'] : null, 'source' => 'platform'];
            }
        }
        foreach (self::candidates($provider, $model) as $name) {
            $stored = self::stored($provider, $name);
            if ($stored !== null) {
                return $stored + ['source' => 'list'];
            }
        }

        return null;
    }

    /**
     * El costo en USD de unos tokens con un precio. Lo leído de la caché sin precio propio va al precio de entrada (es
     * lo más que puede costar).
     *
     * @param  array{input: float, output: float, cache_read: float|null}  $price
     */
    public static function cost(array $price, int $input, int $output, int $cacheRead = 0, int $cacheWrite = 0): float
    {
        return round(($input * $price['input'] + $cacheWrite * $price['input'] + $output * $price['output']
            + $cacheRead * ($price['cache_read'] ?? $price['input'])) / 1_000_000, 6);
    }

    /**
     * Los modelos con precio de lista de esos proveedores, para la calculadora (Claude primero, con su precio de la
     * plataforma). Con `$only`, solo esos modelos de cada proveedor.
     *
     * @param  list<string>  $providers
     * @param  array<string, list<string>>  $only  proveedor → modelos
     * @return list<array{provider: string, model: string, input: float, output: float, cache_read: float|null, source: string}>
     */
    public static function catalog(array $providers, array $only = []): array
    {
        $out = [];
        if (in_array(AiProviders::ANTHROPIC, $providers, true)) {
            foreach (AiModels::ids() as $id) {
                $price = self::list(AiProviders::ANTHROPIC, $id);
                if ($price !== null) {
                    $out[] = ['provider' => AiProviders::ANTHROPIC, 'model' => $id] + $price;
                }
            }
        }
        $rest = array_values(array_diff($providers, [AiProviders::ANTHROPIC]));
        if ($rest === []) {
            return $out;
        }
        $query = DB::table('ai_model_prices')->whereIn('provider', $rest)->orderBy('provider')->orderBy('model');
        foreach ($query->get(['provider', 'model', 'input', 'output', 'cache_read']) as $row) {
            $provider = (string) $row->provider;
            if (isset($only[$provider]) && ! in_array((string) $row->model, $only[$provider], true)) {
                continue;
            }
            $out[] = ['provider' => $provider, 'model' => (string) $row->model, 'input' => (float) $row->input, 'output' => (float) $row->output,
                'cache_read' => $row->cache_read === null ? null : (float) $row->cache_read, 'source' => 'list'];
        }

        return $out;
    }

    /**
     * El nombre tal cual y, si termina en una fecha, sin ella.
     *
     * @return list<string>
     */
    private static function candidates(string $provider, string $model): array
    {
        $names = [$model];
        $bare = (string) preg_replace('/-(\d{8}|\d{4}-\d{2}-\d{2})$/', '', $model);
        if ($bare !== $model && $bare !== '') {
            $names[] = $bare;
        }
        if ($provider === AiProviders::ANTHROPIC) {
            $names = array_merge($names, array_map(fn (string $n) => str_replace('.', '-', $n), $names));
        }

        return array_values(array_unique($names));
    }

    /** @return array{input: float, output: float, cache_read: float|null}|null */
    private static function stored(string $provider, string $model): ?array
    {
        $row = DB::table('ai_model_prices')->where('provider', $provider)->where('model', $model)->first(['input', 'output', 'cache_read']);

        return $row === null ? null : ['input' => (float) $row->input, 'output' => (float) $row->output, 'cache_read' => $row->cache_read === null ? null : (float) $row->cache_read];
    }
}
