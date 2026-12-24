<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Intelligence\Ai\Agent\Models\AgentMoment;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Moments\AgentMoments;
use App\Domain\Intelligence\Ai\Agent\Moments\MomentRefused;
use App\Domain\Intelligence\Ai\Agent\Moments\MomentUntil;
use App\Domain\Intelligence\Ai\Agent\Moments\SaveMoment;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * El aviso del momento (0.93.0, docs/diseno/reglas-y-ritmo.md §4): lo que el agente tiene que saber ahora y deja de valer solo. Dentro de
 * /api/w/{workspace}. Verlos: quien usa la bandeja. Ponerlos: quien administra el agente, y quien atiende cuando sale de un problema por el
 * que muchos están escribiendo. Cambiarlo o quitarlo: quien administra o quien lo puso.
 */
final class AgentMomentController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly SaveMoment $save) {}

    /** GET agent/moments */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json($this->list());
    }

    /** POST agent/moments {text, until?: atajo, at?: «2026-12-24T15:00», incident?} */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $workspace = $this->current->get();
        $data = $request->validate(self::rules() + ['incident' => ['nullable', 'string', 'max:40']]);
        $incident = isset($data['incident']) ? (ChatIncident::findByPublicId($data['incident']) ?? abort(404)) : null;
        if ($incident === null) {
            Gate::authorize('ws.manageInbox');
        }
        self::guard(fn () => $this->save->create($workspace, (string) ($data['text'] ?? ''), MomentUntil::resolve($workspace, $data['until'] ?? null, $data['at'] ?? null), self::user($request), $incident?->id));

        return response()->json($this->list(), 201);
    }

    /** PATCH agent/moments/{moment} {text?, until?, at?} */
    public function update(Request $request, string $moment): JsonResponse
    {
        $found = $this->mine($request, $moment);
        $data = $request->validate(self::rules());
        $workspace = $this->current->get();
        self::guard(fn () => $this->save->update($found, isset($data['text']) ? (string) $data['text'] : null,
            isset($data['until']) || isset($data['at']) ? MomentUntil::resolve($workspace, $data['until'] ?? null, $data['at'] ?? null) : null, self::user($request)));

        return response()->json($this->list());
    }

    /** DELETE agent/moments/{moment} */
    public function destroy(Request $request, string $moment): JsonResponse
    {
        $this->save->remove($this->mine($request, $moment), self::user($request));

        return response()->json($this->list());
    }

    /** @return array<string, mixed> */
    private function list(): array
    {
        $workspace = $this->current->get();
        $moments = AgentMoments::live($workspace->id);
        $people = User::query()->whereIn('id', $moments->pluck('created_by')->filter()->unique()->all())->pluck('name', 'id');
        $incidents = ChatIncident::query()->whereIn('id', $moments->pluck('incident_id')->filter()->unique()->all())->get()->keyBy('id');
        $manages = Gate::allows('ws.manageInbox');
        $me = (string) auth()->id();

        return [
            'max' => AgentMoments::MAX, 'max_days' => AgentMoments::MAX_DAYS, 'length' => AgentMoments::LENGTH, 'can_add' => $manages,
            // Con el agente apagado se puede dejar puesto, pero nadie lo cuenta: el panel lo dice.
            'agent_on' => (bool) AgentSettings::current($workspace->id)->enabled,
            'presets' => MomentUntil::presets($workspace),
            'data' => array_values($moments->map(fn (AgentMoment $m): array => [
                'id' => $m->publicId(), 'text' => $m->text, 'ends_at' => $m->ends_at->toIso8601String(), 'local' => MomentUntil::local($workspace, CarbonImmutable::instance($m->ends_at)),
                'until' => AgentMoments::until($workspace, CarbonImmutable::instance($m->ends_at)), 'by' => $people->get((string) $m->created_by), 'created_at' => $m->created_at->toIso8601String(),
                'incident' => ($incident = $incidents->get((string) $m->incident_id)) !== null ? ['id' => $incident->publicId(), 'name' => $incident->name()] : null,
                'can_change' => $manages || $m->created_by === $me,
            ])->all()),
        ];
    }

    private function mine(Request $request, string $moment): AgentMoment
    {
        Gate::authorize('ws.useInbox');
        $found = AgentMoment::findByPublicId($moment) ?? abort(404);
        if ($found->created_by !== self::user($request)) {
            Gate::authorize('ws.manageInbox');
        }

        return $found;
    }

    /** @return array<string, list<mixed>> */
    private static function rules(): array
    {
        return ['text' => ['nullable', 'string', 'max:2000'], 'until' => ['nullable', Rule::in(MomentUntil::PRESETS)], 'at' => ['nullable', 'string', 'max:20']];
    }

    private static function user(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    /** @param callable(): mixed $do */
    private static function guard(callable $do): void
    {
        try {
            $do();
        } catch (MomentRefused $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
    }
}
