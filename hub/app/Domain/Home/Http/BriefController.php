<?php

declare(strict_types=1);

namespace App\Domain\Home\Http;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPresenter;
use App\Domain\Home\Brief\BriefStates;
use App\Domain\Home\Brief\Fixes\Fixes;
use App\Domain\Home\Brief\MorningBrief;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * «Para hoy» y sus arreglos (0.89.0, docs/diseno/se-mantiene-solo.md §2). Lo ve quien ve el Inicio (`viewDashboards`); cada arreglo pide
 * además el permiso de lo que hace (`FixHandler`).
 *
 * - `GET home/brief`: la misma lista del Inicio, sin contar como visita; la usa «Pregúntale a la IA». `POST home/brief/seen {keys}`: ya los vio ahí.
 * - `POST home/brief/{key}/prepare {input?}`: la hoja del arreglo. No cambia nada.
 * - `POST home/brief/{key}/apply {mode, input?, seen}`: aprobarlo, cambiarlo, dejárselo a quien administra… `POST home/brief/{key}/undo`: deshacerlo.
 */
final class BriefController
{
    /** Lo más largo que se escribe en una hoja: la respuesta a una pregunta del agente. */
    private const TEXT_MAX = 5000;

    public function __construct(private readonly CurrentWorkspace $current, private readonly Fixes $fixes) {}

    public function index(Request $request, MorningBrief $brief): JsonResponse
    {
        $context = $this->context($request);

        return response()->json(BriefPresenter::present($this->current->get(), $context, $brief->for($this->current->get(), $context), markSeen: false));
    }

    public function seen(Request $request): Response
    {
        $context = $this->context($request);
        $data = $request->validate(['keys' => ['required', 'array', 'max:20'], 'keys.*' => ['string', 'regex:/^[A-Za-z0-9_:.\\-]{1,120}$/']]);
        BriefStates::markSeen($this->current->get(), (string) $context->userId, array_values(array_map(strval(...), $data['keys'])));

        return response()->noContent();
    }

    public function prepare(Request $request, string $key): JsonResponse
    {
        $context = $this->context($request);
        $data = $request->validate(self::input());

        return response()->json($this->fixes->prepare($this->current->get(), self::user($request), $context, $key, $data['input'] ?? []));
    }

    public function apply(Request $request, string $key): JsonResponse
    {
        $context = $this->context($request);
        $data = $request->validate(['mode' => ['required', 'string', 'regex:/^[a-z_]{1,30}$/'], 'seen' => ['present', 'array', 'max:20'], 'seen.*' => [self::plain()]] + self::input());

        return response()->json($this->fixes->apply($this->current->get(), self::user($request), $context, $key, $data['mode'], $data['input'] ?? [], $data['seen']));
    }

    public function undo(Request $request, string $key): JsonResponse
    {
        $context = $this->context($request);

        return response()->json($this->fixes->undo($this->current->get(), self::user($request), $context, $key));
    }

    private function context(Request $request): BriefContext
    {
        Gate::authorize('ws.viewDashboards');

        return BriefContext::for($this->current->get(), $this->current->role() ?? WorkspaceRole::Viewer, self::user($request)->id);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @return array<string, mixed> lo que se elige o se escribe en una hoja: textos, números y listas cortas; cada arreglo lee lo suyo */
    private static function input(): array
    {
        return ['input' => ['sometimes', 'array', 'max:20'], 'input.*' => [self::plain(lists: true)]];
    }

    /** @return Closure(string, mixed, Closure): void */
    private static function plain(bool $lists = false): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($lists): void {
            $ok = $value === null || is_int($value) || is_float($value) || is_bool($value) || (is_string($value) && mb_strlen($value) <= self::TEXT_MAX)
                || ($lists && is_array($value) && count($value) <= 20 && array_filter($value, fn (mixed $v) => ! is_string($v) || mb_strlen($v) > 200) === []);
            if (! $ok) {
                $fail(__('brief.fix.errors.input'));
            }
        };
    }
}
