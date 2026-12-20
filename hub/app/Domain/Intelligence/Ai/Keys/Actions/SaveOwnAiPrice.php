<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Actions;

use App\Domain\Intelligence\Ai\Keys\Support\AiPrices;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * El precio que el negocio escribe para un modelo de su clave de OpenAI o Gemini (0.71.0, Ajustes → IA): queda en
 * `settings.ai.prices` y lo del mes en curso de ese modelo se vuelve a calcular con él (`recost`), así «lo que va del
 * mes» cuadra con lo que verá en su proveedor. Quitarlo vuelve al precio de la lista pública (o a 0 si no hay).
 *
 * Solo cambia `ai_usage` (por día, función y modelo); lo de cada persona (`ai_usage_users`) se queda con el costo de
 * cuando se usó.
 */
final class SaveOwnAiPrice
{
    /**
     * @param  array{input: float, output: float, cache_read: float|null}  $price
     * @return int filas del mes que se recalcularon
     */
    public function save(Workspace $workspace, string $provider, string $model, array $price): int
    {
        $prices = AiPrices::own($workspace->settings);
        $key = AiPrices::key($provider, $model);
        if (! isset($prices[$key]) && count($prices) >= AiPrices::MAX_OWN) {
            throw ValidationException::withMessages(['model' => __('Puedes guardar hasta :max precios. Quita uno que ya no uses.', ['max' => AiPrices::MAX_OWN])]);
        }
        $prices[$key] = $price;
        $this->store($workspace, $prices);

        return $this->recost($workspace, $provider, $model, $price);
    }

    /** @return int filas del mes que se recalcularon */
    public function remove(Workspace $workspace, string $provider, string $model): int
    {
        $prices = AiPrices::own($workspace->settings);
        unset($prices[AiPrices::key($provider, $model)]);
        $this->store($workspace, $prices);
        $list = AiPrices::list($provider, $model);

        return $this->recost($workspace, $provider, $model, $list === null ? null : ['input' => $list['input'], 'output' => $list['output'], 'cache_read' => $list['cache_read']]);
    }

    /**
     * Lo del mes en curso de ese modelo con la clave del negocio, con el precio nuevo (sin precio, 0).
     *
     * @param  array{input: float, output: float, cache_read: float|null}|null  $price
     */
    public function recost(Workspace $workspace, string $provider, string $model, ?array $price): int
    {
        $input = $price['input'] ?? 0.0;
        $output = $price['output'] ?? 0.0;
        $cache = $price === null ? 0.0 : ($price['cache_read'] ?? $price['input']);

        // La misma cuenta de `AiPrices::cost`, en la base y con los precios como parámetros.
        return DB::update(
            'UPDATE ai_usage SET cost_usd = ROUND((tokens_in * ? + cache_write * ? + tokens_out * ? + cache_read * ?) / 1000000, 6)
                WHERE workspace_id = ? AND source = ? AND provider = ? AND model = ? AND date >= ?',
            [$input, $input, $output, $cache, $workspace->id, 'own', $provider, $model, now()->startOfMonth()->toDateString()],
        );
    }

    /** @param array<string, array{input: float, output: float, cache_read: float|null}> $prices */
    private function store(Workspace $workspace, array $prices): void
    {
        $settings = $workspace->settings ?? [];
        data_set($settings, AiPrices::SETTING, $prices);
        $workspace->settings = $settings;
        $workspace->save();
    }
}
