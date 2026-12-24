<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Http;

use App\Domain\AgentApps\Actions\ConnectApp;
use App\Domain\AgentApps\Actions\DisconnectApp;
use App\Domain\AgentApps\Actions\SetAppTool;
use App\Domain\AgentApps\Actions\StartLogin;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Support\AppCheck;
use App\Domain\AgentApps\Support\AppLink;
use App\Domain\AgentApps\Support\AppProblems;
use App\Domain\AgentApps\Support\AppServices;
use App\Domain\AgentApps\Support\AppView;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Otras apps conectadas con un enlace (0.90.0, docs/diseno/conexiones-abiertas.md §4). La lista la ve quien usa la bandeja (`ws.useInbox`);
 * conectar, ver lo que sabe hacer cada una, prender y desconectar, quien administra (`ws.manageWorkspace`): ahí van claves del negocio. El enlace y
 * la clave entran, pero nunca salen.
 *
 * Lo que no se pudo con la app contesta 422 con `reason` (`AppError::REASONS`), la frase para la persona y el campo donde se arregla.
 */
final class AgentAppController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET agent/apps */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(AppView::index($this->current->get()));
    }

    /** GET agent/apps/{app} */
    public function show(string $app): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json(['app' => AppView::detail(self::find($app))]);
    }

    /** POST agent/apps {link?, service?, key?, header?}: conectada, o `needs` (`login`: con la cuenta; `key`: con una clave). */
    public function store(Request $request, ConnectApp $connect): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        [$link, $name] = self::link($request);
        $app = $this->tryIt(fn () => $connect->handle($this->current->get(), $link, self::user($request)), $name, $link);

        return $app instanceof AgentApp ? response()->json(['app' => AppView::detail($app)], 201)
            : response()->json(['needs' => $app, 'service' => $link->service, 'name' => $name, 'host' => $link->host]);
    }

    /** PUT agent/apps/{app} {name?} o {link?, key?, header?}: cambiarle el nombre, o el enlace y la clave si ya no dejan entrar. */
    public function update(Request $request, string $app, ConnectApp $connect): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = self::find($app);
        $data = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:'.AgentApp::NAME_MAX]], [], ['name' => __('el nombre')]);
        $workspace = $this->current->get();
        if (isset($data['name'])) {
            $model = $connect->rename($workspace, $model, $data['name'], self::user($request));
        }
        if ($request->filled('link') || $request->filled('key')) {
            [$link] = self::link($request, $model);
            $done = $this->tryIt(fn () => $connect->handle($workspace, $link, self::user($request), $model), $model->name, $link);
            if (! $done instanceof AgentApp) {
                return response()->json(['needs' => $done, 'service' => $link->service, 'name' => $model->name, 'host' => $link->host]);
            }
            $model = $done;
        }

        return response()->json(['app' => AppView::detail($model)]);
    }

    /** POST agent/apps/login {link?, service?}: a dónde ir para entrar con la cuenta. Vuelve a `/oauth/apps/callback`. */
    public function login(Request $request, StartLogin $start): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        [$link, $name] = self::link($request);

        return response()->json(['url' => $this->tryIt(fn (): string => $start->handle($this->current->get(), (string) self::user($request), $link->url, $link->service), $name, $link)]);
    }

    /** POST agent/apps/{app}/login: volver a entrar a una que ya no deja. */
    public function relogin(Request $request, string $app, StartLogin $start): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = self::find($app);

        return response()->json(['url' => $this->tryIt(fn (): string => $start->handle($this->current->get(), (string) self::user($request), (string) $model->secret('url'), $model->service, $model), $model->name)]);
    }

    /** POST agent/apps/{app}/check: «Revisar ahora». */
    public function check(Request $request, string $app, AppCheck $check): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = self::find($app);
        $key = 'ws:'.$model->workspace_id.':agent-apps:check';
        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('igr-ai.apps.checks_per_hour', 30)))) {
            throw new ThrottleRequestsException(__('Ya revisaste muchas veces en la última hora. Espera un poco y vuelve a intentarlo.'));
        }
        RateLimiter::hit($key, 3600);
        $ok = $check->now($model, sure: true, userId: self::user($request));

        return response()->json(['ok' => $ok, 'app' => AppView::detail(self::find($app))]);
    }

    /** PUT agent/apps/{app}/tools {tool, on, …}: prender una con su configuración (`SetAppTool::on`), o apagarla. */
    public function tool(Request $request, string $app, SetAppTool $set): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $workspace = $this->current->get();
        $model = self::find($app);
        $data = $request->validate(['tool' => ['required', 'string', 'max:200'], 'on' => ['required', 'boolean']]);
        try {
            if ($data['on']) {
                $set->on($workspace, $model, $request->all(), self::user($request));
            } elseif (($action = SetAppTool::actionOf($model, $data['tool'])) !== null) {
                $set->off($workspace, $action, self::user($request));
            }
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['status' => __('Otra persona está cambiando esto en este momento. Inténtalo otra vez.')]);
        }

        return response()->json(['app' => AppView::detail($model->refresh()), 'limits' => AppView::limits($workspace)]);
    }

    /** DELETE agent/apps/{app}: con sus acciones, su enlace y sus claves. */
    public function destroy(Request $request, string $app, DisconnectApp $disconnect): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $disconnect->handle($this->current->get(), self::find($app), self::user($request));

        return response()->json(['deleted' => true]);
    }

    /** @return array{0: AppLink, 1: string} lo que pegó y cómo llamar a esa app en una frase */
    private static function link(Request $request, ?AgentApp $app = null): array
    {
        $data = $request->validate([
            'link' => ['sometimes', 'nullable', 'string', 'max:4000'], 'key' => ['sometimes', 'nullable', 'string', 'max:4000'], 'header' => ['sometimes', 'nullable', 'string', 'max:64'],
            'service' => ['sometimes', 'nullable', Rule::in(AppServices::ALL)],
        ], [], ['link' => __('el enlace'), 'key' => __('la clave'), 'header' => __('el nombre del encabezado')]);
        $text = $data['link'] ?? ($app !== null ? $app->secret('url') : null);
        try {
            // Solo cambió la clave: la app es la misma y la clave va donde iba.
            $link = $app !== null && ! isset($data['link']) ? AppLink::read($text, $app->service, $data['key'] ?? null, $data['header'] ?? $app->secret('header'))
                : AppLink::read($text, $data['service'] ?? null, $data['key'] ?? null, $data['header'] ?? null);
        } catch (AppError $e) {
            throw ValidationException::withMessages(['link' => AppProblems::text($e->reason, __('esa app'))]);
        }

        return [$link, AppServices::name($link->service) ?? $link->host];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    private function tryIt(callable $do, string $name, ?AppLink $link = null): mixed
    {
        try {
            return $do();
        } catch (AppError $e) {
            $key = $link?->key !== null && in_array($e->reason, ['auth', 'forbidden'], true);
            $text = AppProblems::text($e->reason, $name, $key ? 'key' : 'none', $link?->kind());

            throw new HttpResponseException(response()->json(['message' => $text, 'reason' => $e->reason, 'errors' => [$key ? 'key' : 'link' => [$text]]], 422));
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['link' => __('Otra persona está cambiando esto en este momento. Inténtalo otra vez.')]);
        }
    }

    private static function find(string $publicId): AgentApp
    {
        return AgentApp::findByPublicId($publicId) ?? abort(404);
    }

    private static function user(Request $request): ?string
    {
        $user = $request->user();

        return $user instanceof User ? $user->id : null;
    }
}
