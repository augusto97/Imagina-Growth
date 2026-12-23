<?php

use App\Domain\Platform\Http\ImpersonationGuard;
use App\Domain\Platform\Http\RefreshPlatformSettings;
use App\Http\Middleware\FrameGuard;
use App\Http\Middleware\MemoizeSafeRequests;
use App\Http\Middleware\ResolveWorkspace;
use App\Http\Middleware\TrackUserSession;
use App\Support\Http\ErrorTexts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::group([], base_path('routes/ingest.php'));
            // Endpoints públicos de cada módulo (enlaces rastreados, bajas, preferencias,
            // webhooks de proveedores): sin sesión ni CSRF, protegidos por token o firma.
            foreach (glob(base_path('routes/public/*.php')) ?: [] as $file) {
                Route::group([], $file);
            }
        },
    )
    // Tiempo real (Reverb, hub/CLAUDE.md §13): la SPA autoriza los canales privados con su
    // sesión de Sanctum en /api/broadcasting/auth (statefulApi pone sesión y CSRF).
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']])
    ->withMiddleware(function (Middleware $middleware): void {
        // Ajustes de la plataforma (F17): si cambiaron en otro proceso desde que este los aplicó, los vuelve a aplicar.
        $middleware->prepend(RefreshPlatformSettings::class);
        $middleware->statefulApi();
        // Sesiones activas (0.34.0, A14): cada sesión de la SPA queda anotada y una cerrada desde otro equipo sale aquí.
        // Memoria de las peticiones de lectura (docs/rendimiento.md): lo que una pantalla pide varias veces se calcula una vez.
        // «Entrar como esta persona» (0.68.0): antes de anotar la sesión, revisa la entrada y frena lo que no se hace adentro.
        $middleware->api(append: [ImpersonationGuard::class, TrackUserSession::class, MemoizeSafeRequests::class]);
        $middleware->web(append: [FrameGuard::class]);
        $middleware->alias(['workspace' => ResolveWorkspace::class]);
        // Sin sesión (0.67.0): la API, la ingesta y /auth responden 401 en JSON aunque el pedido no diga Accept: application/json;
        // el resto va a la pantalla de entrar de la SPA. Antes, `auth:sanctum` buscaba la ruta «login», que no existe, y daba 500.
        $middleware->redirectGuestsTo(
            fn (Request $request): ?string => $request->is('api/*', 'v1/*', 'auth/*', 'oauth/*', 'mcp/*') ? null : '/login',
        );
        // Proxies de confianza (S8): solo los de IGR_TRUSTED_PROXIES (config/trustedproxy.php, por defecto el Caddy de la
        // máquina en 127.0.0.1 y ::1) y solo los encabezados que ese Caddy escribe; Prefix, Port y los de AWS no.
        // X-Forwarded-Host tampoco (0.67.0, F9): Caddy pasa el Host tal cual y un X-Forwarded-Host del visitante cambiaba
        // la marca blanca, los enlaces y las URL firmadas de la respuesta.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('v1/*') || $request->is('auth/*') || $request->expectsJson(),
        );
        // «Sin permiso» sin un motivo propio sale en el idioma de la persona, no con el texto en inglés de Laravel (0.68.0).
        $exceptions->map(function (AuthorizationException $e): AuthorizationException {
            if ($e->getMessage() !== 'This action is unauthorized.') {
                return $e;
            }
            $copy = (new AuthorizationException(__('This action is unauthorized.'), $e->getCode(), $e))->setResponse($e->response());

            return $e->hasStatus() ? $copy->withStatus($e->status()) : $copy;
        });
        // Un error que nadie redactó («Server Error», «No query results for model…») llega en palabras de la persona (0.84.0).
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request): Response => ErrorTexts::translate($response, $request));
    })->create();
