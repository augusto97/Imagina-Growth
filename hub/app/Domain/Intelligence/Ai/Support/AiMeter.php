<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Usage\UsageActivity;
use App\Domain\Intelligence\Ai\Data\AiUsage;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Cache\RequestMemo;
use Illuminate\Support\Facades\DB;

/**
 * Costo y tope de la IA (inteligencia.md §6.1): cada llamada suma sus tokens y su
 * costo en `ai_usage` (por día, función y modelo), y el gasto del mes se compara
 * con el tope del espacio de trabajo antes de llamar. Desde la 0.40.0 («Consumo»), la
 * parte que pidió una persona (`AiActor::current`) también suma en `ai_usage_users`
 * (por día, persona y función); lo automático es el total menos lo de las personas.
 */
final class AiMeter
{
    /** Dónde guarda el negocio el tope de su propia clave (`workspaces.settings`, USD al mes). */
    public const OWN_BUDGET = 'ai.own_budget_usd';

    /**
     * Costo en USD. `cacheWrite` es lo escrito en la caché en total; `cacheWrite1h`, la parte con TTL de una hora (se
     * cobra al doble de la entrada en lugar de 1,25×; 0.6.0).
     */
    public static function cost(string $model, int $input, int $output, int $cacheRead = 0, int $cacheWrite = 0, int $cacheWrite1h = 0): float
    {
        $p = (array) config("igr-ai.pricing.{$model}", []);
        $oneHour = min(max(0, $cacheWrite1h), $cacheWrite);
        $rate1h = (float) ($p['cache_write_1h'] ?? (2 * (float) ($p['input'] ?? 0)));

        return round(($input * (float) ($p['input'] ?? 0) + $output * (float) ($p['output'] ?? 0)
            + $cacheRead * (float) ($p['cache_read'] ?? 0) + ($cacheWrite - $oneHour) * (float) ($p['cache_write'] ?? 0)
            + $oneHour * $rate1h) / 1_000_000, 6);
    }

    /**
     * `own` (0.70.0): la llamada fue con la clave del negocio (`ai_usage.source = own`): queda en su consumo, pero no
     * cuenta para el tope del plan, que es lo que paga la plataforma. `provider` (0.71.0): con qué proveedor fue
     * (`ai_usage.provider`; lo de la plataforma siempre es Anthropic).
     */
    public function record(string $workspaceId, string $feature, string $model, AiUsage $usage, bool $own = false, string $provider = 'anthropic'): void
    {
        // El cupo cambió: si esta petición de lectura ya preguntó si la IA estaba disponible, se vuelve a leer.
        RequestMemo::current()->forget(AiAvailability::MEMO_BUCKET, $workspaceId);
        $date = now()->toDateString();
        DB::table('ai_usage')->upsert([[
            'workspace_id' => $workspaceId, 'date' => $date, 'feature' => mb_substr($feature, 0, 32), 'model' => mb_substr($model, 0, 48),
            'source' => $own ? 'own' : 'platform', 'provider' => $own ? mb_substr($provider, 0, 16) : 'anthropic', 'requests' => $usage->requests, 'tokens_in' => $usage->inputTokens, 'tokens_out' => $usage->outputTokens,
            'cache_read' => $usage->cacheReadTokens, 'cache_write' => $usage->cacheWriteTokens, 'cost_usd' => $usage->costUsd,
        ]], ['workspace_id', 'date', 'feature', 'model', 'source', 'provider'], [
            'requests' => DB::raw('requests + VALUES(requests)'),
            'tokens_in' => DB::raw('tokens_in + VALUES(tokens_in)'),
            'tokens_out' => DB::raw('tokens_out + VALUES(tokens_out)'),
            'cache_read' => DB::raw('cache_read + VALUES(cache_read)'),
            'cache_write' => DB::raw('cache_write + VALUES(cache_write)'),
            'cost_usd' => DB::raw('cost_usd + VALUES(cost_usd)'),
        ]);
        $userId = AiActor::current();
        if ($userId !== null) {
            DB::table('ai_usage_users')->upsert([[
                'workspace_id' => $workspaceId, 'date' => $date, 'user_id' => $userId, 'feature' => mb_substr($feature, 0, 32),
                'requests' => $usage->requests, 'tokens_in' => $usage->inputTokens, 'tokens_out' => $usage->outputTokens,
                'cache_read' => $usage->cacheReadTokens, 'cache_write' => $usage->cacheWriteTokens, 'cost_usd' => $usage->costUsd,
            ]], ['workspace_id', 'date', 'user_id', 'feature'], [
                'requests' => DB::raw('requests + VALUES(requests)'),
                'tokens_in' => DB::raw('tokens_in + VALUES(tokens_in)'),
                'tokens_out' => DB::raw('tokens_out + VALUES(tokens_out)'),
                'cache_read' => DB::raw('cache_read + VALUES(cache_read)'),
                'cache_write' => DB::raw('cache_write + VALUES(cache_write)'),
                'cost_usd' => DB::raw('cost_usd + VALUES(cost_usd)'),
            ]);
        }
        UsageActivity::touch($workspaceId);
    }

    /** Gasto del mes en curso con la clave de la plataforma (USD); lo de la clave del negocio no cuenta para el tope. */
    public function spentThisMonth(string $workspaceId): float
    {
        return (float) DB::table('ai_usage')->where('workspace_id', $workspaceId)->where('source', 'platform')
            ->where('date', '>=', now()->startOfMonth()->toDateString())->sum('cost_usd');
    }

    /** Gasto del mes en curso con la clave del negocio (USD): estimado con los precios que conocemos. */
    public function ownSpentThisMonth(string $workspaceId): float
    {
        return (float) DB::table('ai_usage')->where('workspace_id', $workspaceId)->where('source', 'own')
            ->where('date', '>=', now()->startOfMonth()->toDateString())->sum('cost_usd');
    }

    /** El tope mensual que el negocio le puso a su propia clave (0.78.0); null = sin tope, como nace. */
    public function ownBudget(?Workspace $workspace): ?float
    {
        $limit = data_get($workspace->settings ?? [], self::OWN_BUDGET);

        return is_numeric($limit) && (float) $limit > 0 ? (float) $limit : null;
    }

    public function withinOwnBudget(string $workspaceId): bool
    {
        $limit = $this->ownBudget(Workspace::query()->find($workspaceId));

        return $limit === null || $this->ownSpentThisMonth($workspaceId) < $limit;
    }

    /** Si el plan incluye el módulo de IA (también para usarla con la clave del negocio, 0.70.0). */
    public function planAllows(string $workspaceId): bool
    {
        $workspace = Workspace::query()->find($workspaceId);

        return $workspace === null || app(Entitlements::class)->allows($workspace, 'ai');
    }

    public function withinBudget(string $workspaceId): bool
    {
        return $this->spentThisMonth($workspaceId) < $this->budget($workspaceId);
    }

    /** Tope del mes: el del plan (M21) o, sin plan, `igr-ai.monthly_budget_usd`. Con el módulo de IA apagado, 0. */
    public function budget(string $workspaceId): float
    {
        $workspace = Workspace::query()->find($workspaceId);

        return $workspace === null ? (float) config('igr-ai.monthly_budget_usd', 25) : $this->budgetFor($workspace);
    }

    /** El tope del mes de un espacio de trabajo ya cargado (Plataforma → IA lo pide para cada cliente, 0.71.0). */
    public function budgetFor(Workspace $workspace): float
    {
        $default = (float) config('igr-ai.monthly_budget_usd', 25);
        $entitlements = app(Entitlements::class);
        if (! $entitlements->allows($workspace, 'ai')) {
            return 0.0;
        }

        return (float) ($entitlements->limit($workspace, 'ai_budget_usd') ?? $default);
    }
}
