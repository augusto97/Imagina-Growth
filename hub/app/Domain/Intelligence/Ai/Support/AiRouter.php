<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use App\Domain\Intelligence\Ai\Data\AiRoute;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Keys\Support\AiKeyStatus;
use App\Domain\Intelligence\Ai\Keys\Support\AiProviders;
use App\Domain\Intelligence\Ai\Keys\Support\AiRouting;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Cache\RequestMemo;

/**
 * Con qué se atiende cada función de IA en un espacio de trabajo (0.70.0). Es **la** regla; el gateway, la
 * disponibilidad y Ajustes → IA la usan. En este orden:
 *
 * 1. Lo que el negocio eligió para esa función o su grupo (`AiRouting`) con un proveedor del que conectó la clave: con
 *    su clave (lo paga él; no cuenta para el tope del plan).
 * 2. Si la plataforma paga (`AiAccess::platformPays`): su clave con sus modelos y su esfuerzo (`AiModels::resolve`).
 * 3. Si no, y el negocio conectó su clave de Anthropic: esa clave con los modelos de fábrica de la función.
 * 4. Si no, no hay IA para esa función (`missing` dice por qué).
 *
 * Las claves y lo elegido se leen una vez por petición de lectura (`RequestMemo`); en los trabajos de la cola, en cada
 * llamada (una consulta, nada frente a lo que tarda la IA).
 */
final class AiRouter
{
    /** La función con que se pregunta si «hay IA» en un negocio: la del agente, del grupo principal. */
    public const PRIMARY = 'sales_agent';

    public const MEMO_BUCKET = 'ai.routing';

    public function route(string $workspaceId, string $feature = self::PRIMARY): ?AiRoute
    {
        if (! AiAccess::enabled()) {
            return null;
        }
        $setup = self::setup($workspaceId);
        $platform = AiModels::resolve($feature);
        $choice = AiRouting::choiceFor($setup['choices'], $feature, $platform['tier']);
        if ($choice !== null && $choice['provider'] !== AiRouting::PLATFORM && isset($setup['keys'][$choice['provider']])) {
            return self::own($choice['provider'], $setup['keys'][$choice['provider']], $choice['model'], $choice['effort'], $platform);
        }
        if (AiAccess::platformPays()) {
            return new AiRoute(AiProviders::ANTHROPIC, false, AiAccess::platformKey(), $platform['model'], $platform['effort'],
                $platform['max_tokens'], $platform['tier'], $platform['cache_ttl']);
        }
        if (isset($setup['keys'][AiProviders::ANTHROPIC])) {
            $factory = AiModels::factory($feature);

            return self::own(AiProviders::ANTHROPIC, $setup['keys'][AiProviders::ANTHROPIC], $factory['model'], $factory['effort'], $platform);
        }

        return null;
    }

    /**
     * Por qué no hay con qué atender esa función (cuando `route` da null): `disabled` (la IA apagada, o solo la
     * plataforma paga y le falta su clave), `own_key` (el negocio puede usar su clave y no la conectó) u `own_models`
     * (conectó una clave, pero falta elegir qué modelo usa esta función). Desde la 0.81.0, si a la plataforma le falta su
     * clave pero deja usar claves propias, también es `own_key`: el negocio lo resuelve solo, sin esperar a nadie.
     */
    public function missing(string $workspaceId, string $feature = self::PRIMARY): string
    {
        if (! AiAccess::ownKeysAllowed()) {
            return 'disabled';
        }

        return self::setup($workspaceId)['keys'] === [] ? 'own_key' : 'own_models';
    }

    /**
     * Las claves conectadas del negocio (vacío si la plataforma no deja usar claves propias). Nunca sale de aquí la
     * clave hacia la API: solo el proveedor, la pista y el estado.
     *
     * @return array<string, array{status: string, hint: string|null, last_error: string|null, models: list<string>}>
     */
    public function keys(string $workspaceId): array
    {
        $out = [];
        foreach (self::setup($workspaceId)['keys'] as $provider => $key) {
            $out[$provider] = ['status' => $key['status'], 'hint' => $key['hint'], 'last_error' => $key['last_error'], 'models' => $key['models']];
        }

        return $out;
    }

    /** ¿La clave del negocio con la que se atiende esa función dejó de servir? (0.77.0: sin saldo, revocada, sin permiso). */
    public function failing(string $workspaceId, AiRoute $route): bool
    {
        $key = $route->own ? (self::setup($workspaceId)['keys'][$route->provider] ?? null) : null;

        return $key !== null && AiKeyStatus::stops($key['status'], $key['last_error'], $key['alert'], $route->model);
    }

    /** Olvida lo leído en esta petición (al conectar, cambiar o quitar una clave o una elección). */
    public static function forget(string $workspaceId): void
    {
        RequestMemo::current()->forget(self::MEMO_BUCKET, $workspaceId);
        RequestMemo::current()->forget(AiAvailability::MEMO_BUCKET, $workspaceId);
    }

    /**
     * @param  array{secret: string, status: string, hint: string|null, last_error: string|null, alert: string|null, models: list<string>}  $key
     * @param  array{model: string, effort: string|null, max_tokens: int, tier: string, source: string, cache_ttl: '1h'|null}  $platform
     */
    private static function own(string $provider, array $key, string $model, ?string $effort, array $platform): AiRoute
    {
        if ($effort !== null && ! in_array($effort, AiProviders::efforts($provider, $model), true)) {
            $effort = null;
        }

        // Solo llegan proveedores conocidos (claves filtradas con `AiProviders::valid` y elecciones validadas).
        $provider = match ($provider) {
            'openai' => 'openai',
            'gemini' => 'gemini',
            'openrouter' => 'openrouter',
            default => 'anthropic',
        };

        return new AiRoute($provider, true, $key['secret'], $model, $effort, $platform['max_tokens'], $platform['tier'],
            $provider === AiProviders::ANTHROPIC ? $platform['cache_ttl'] : null);
    }

    /**
     * @return array{choices: array{main: array{provider: string, model: string, effort: string|null}|null, fast: array{provider: string, model: string, effort: string|null}|null, features: array<string, array{provider: string, model: string, effort: string|null}>}, keys: array<string, array{secret: string, status: string, hint: string|null, last_error: string|null, alert: string|null, models: list<string>}>}
     */
    private static function setup(string $workspaceId): array
    {
        /** @var array{choices: array{main: array{provider: string, model: string, effort: string|null}|null, fast: array{provider: string, model: string, effort: string|null}|null, features: array<string, array{provider: string, model: string, effort: string|null}>}, keys: array<string, array{secret: string, status: string, hint: string|null, last_error: string|null, alert: string|null, models: list<string>}>} */
        return RequestMemo::current()->remember(self::MEMO_BUCKET, $workspaceId, fn (): array => self::load($workspaceId), 16);
    }

    /**
     * @return array{choices: array{main: array{provider: string, model: string, effort: string|null}|null, fast: array{provider: string, model: string, effort: string|null}|null, features: array<string, array{provider: string, model: string, effort: string|null}>}, keys: array<string, array{secret: string, status: string, hint: string|null, last_error: string|null, alert: string|null, models: list<string>}>}
     */
    private static function load(string $workspaceId): array
    {
        $settings = Workspace::query()->whereKey($workspaceId)->value('settings');
        $settings = is_string($settings) ? json_decode($settings, true) : $settings;
        $choices = AiRouting::read(is_array($settings) ? $settings : null);
        $keys = [];
        if (AiAccess::ownKeysAllowed()) {
            foreach (AiProviderKey::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->get() as $row) {
                if (! AiProviders::valid($row->provider) || trim($row->secret) === '') {
                    continue;
                }
                $keys[$row->provider] = ['secret' => $row->secret, 'status' => $row->status, 'hint' => $row->hint, 'last_error' => $row->last_error, 'alert' => $row->alert_state, 'models' => $row->modelIds()];
            }
        }

        return ['choices' => $choices, 'keys' => $keys];
    }
}
