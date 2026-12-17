<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Http\WebhookGuard;
use App\Support\Net\ClientIp;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Límites de los avisos entrantes, OAuth y cobros (0.67.0, frente de seguridad C: webhooks). Las respuestas 429 llevan
 * `Retry-After` y un mensaje en español (`WebhookGuard::tooMany`).
 *
 * - `igr-hook-bad`: firmas o tokens malos por red (`ClientIp`), sin tocar los avisos buenos.
 * - `igr-hook-account`: avisos ya verificados por cuenta de la URL y tipo (`igr-hooks.per_minute`).
 * - `igr-hook-verify`: validaciones por GET (LinkedIn, Meta) y el borrado de datos de Meta, por red.
 */
final class SecurityHooksServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for(WebhookGuard::BAD, fn (Request $request) => Limit::perMinute(max(1, (int) config('igr-hooks.bad_per_minute', 60)))
            ->by(ClientIp::key($request))
            ->response(fn (Request $request, array $headers) => WebhookGuard::tooMany((int) ($headers['Retry-After'] ?? 60))));

        RateLimiter::for(WebhookGuard::ACCOUNT, function (Request $request) {
            $hook = (string) $request->attributes->get(WebhookGuard::HOOK, 'hook');

            return Limit::perMinute(WebhookGuard::perMinute($hook))->by($hook.':'.(string) $request->attributes->get(WebhookGuard::ACCOUNT_KEY, ''));
        });

        RateLimiter::for(WebhookGuard::VERIFY, fn (Request $request) => Limit::perMinute(max(1, (int) config('igr-hooks.verify_per_minute', 60)))
            ->by($request->path().'|'.ClientIp::key($request))
            ->response(fn (Request $request, array $headers) => WebhookGuard::tooMany((int) ($headers['Retry-After'] ?? 60))));
    }
}
