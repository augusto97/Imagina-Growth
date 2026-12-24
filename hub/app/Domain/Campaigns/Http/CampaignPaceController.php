<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Http;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Pace\CampaignPace;
use App\Domain\Campaigns\Pace\Pace;
use App\Domain\Campaigns\Pace\PaceForecast;
use App\Domain\Campaigns\Pace\PaceProposal;
use App\Domain\Campaigns\Pace\PaceStatus;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * El ritmo de una campaña (0.93.0, docs/diseno/reglas-y-ritmo.md §5): el que se propone con cifras del negocio, cuándo terminaría con cada uno
 * y en qué va. En un borrador se guarda con lo demás del paso «¿Cuándo sale?» (`PATCH campaigns/{id}`); aquí se cambia el de una que ya está
 * aprobada o saliendo, sin volver a aprobarla: a quién y qué no cambian. Ver: viewDashboards; cambiar: manageMarketing.
 */
final class CampaignPaceController
{
    /** En estos estados el ritmo se cambia sin volver a borrador. */
    private const CHANGEABLE = [Campaign::SCHEDULED, Campaign::PREPARING, Campaign::SENDING, Campaign::PAUSED];

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET campaigns/{campaign}/pace: el que tiene, el que se propone (y de dónde sale) y en qué va. */
    public function show(string $campaign, PaceProposal $proposal, PaceStatus $status, PaceForecast $forecast): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($campaign);
        $workspace = $this->current->get();
        $proposed = $proposal->handle($workspace, $model);

        return response()->json([
            'pace' => Pace::of($model)?->toArray(),
            'status' => $status->handle($workspace, $model),
            'proposal' => ['pace' => $proposed['pace']->toArray(), 'basis' => $proposed['basis'], 'forecast' => $forecast->handle($workspace, $model, $proposed['pace'])],
            // Los chats que esperan ahora mismo: el mismo número del menú y de «Ahora».
            'chats' => CampaignPace::chatsWaiting($workspace->id),
            'team_hours' => self::teamHours($workspace),
        ]);
    }

    /** POST campaigns/{campaign}/pace/preview {pace, send_mode?, send_at?, send_until?}: cuándo terminaría con ese ritmo, sin guardar nada. */
    public function preview(Request $request, string $campaign, PaceForecast $forecast): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = clone $this->find($campaign);
        $data = $request->validate(self::rules(true) + [
            'send_mode' => ['sometimes', Rule::in(Campaign::SEND_MODES)],
            'send_at' => ['sometimes', 'nullable', 'date'],
            'send_until' => ['sometimes', 'nullable', 'date'],
        ]);
        $when = array_intersect_key($data, ['send_mode' => 1, 'send_at' => 1, 'send_until' => 1]);
        foreach (['send_at', 'send_until'] as $field) {
            $when[$field] = isset($when[$field]) ? CarbonImmutable::parse((string) $when[$field])->utc() : (array_key_exists($field, $when) ? null : $model->{$field});
        }
        if ($model->started_at === null && (($when['send_mode'] ?? $model->send_mode) !== $model->send_mode || $when['send_at']?->getTimestamp() !== $model->send_at?->getTimestamp())) {
            // Con otra hora, los grupos de la última revisión ya no dicen desde cuándo le puede llegar a cada quien.
            $model->compliance_check = null;
        }
        $model->forceFill($when);

        return response()->json(['forecast' => $forecast->handle($this->current->get(), $model, Pace::from((array) $data['pace']))]);
    }

    /** PATCH campaigns/{campaign}/pace {pace|null}: el de una aprobada, saliendo o en pausa; null = que salga todo lo que falta. */
    public function update(Request $request, string $campaign, CampaignPace $pace): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        if (! in_array($model->status, self::CHANGEABLE, true)) {
            throw ValidationException::withMessages(['status' => $model->status === Campaign::DRAFT
                ? __('El ritmo de un borrador se elige en el paso «¿Cuándo sale?».')
                : __('Esta campaña ya terminó: su ritmo no se puede cambiar.')]);
        }
        $data = $request->validate(self::rules());
        $pace->change($this->current->get(), $model, Pace::from($data['pace'] ?? null));

        return $this->answer($model);
    }

    /** POST campaigns/{campaign}/pace/chats {ignore}: «Seguir ya» aunque haya chats esperando, o volver a cuidarlos. */
    public function chats(Request $request, string $campaign, CampaignPace $pace): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        $data = $request->validate(['ignore' => ['required', 'boolean']]);
        if (! in_array($model->status, self::CHANGEABLE, true) || Pace::of($model)?->watchesChats() !== true) {
            throw ValidationException::withMessages(['status' => __('Esta campaña no espera por los chats.')]);
        }
        $pace->ignoreChats($this->current->get(), $model, (bool) $data['ignore'], auth()->id() !== null ? (string) auth()->id() : null);

        return $this->answer($model);
    }

    /**
     * Las reglas del ritmo, también para `PATCH campaigns/{id}`.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $required = false): array
    {
        return [
            'pace' => $required ? ['required', 'array'] : ['present', 'nullable', 'array'],
            'pace.size' => ['required_with:pace', 'integer', 'min:'.Pace::MIN_SIZE, 'max:'.Pace::MAX_SIZE],
            'pace.every' => ['required_with:pace', 'integer', Rule::in(Pace::EVERY)],
            // `legal`, `team` o una franja propia {from, to}.
            'pace.hours' => ['sometimes', 'nullable', function (string $attribute, mixed $value, callable $fail): void {
                $between = Pace::from(['size' => Pace::MIN_SIZE, 'hours' => $value])?->between;
                if (is_array($value) ? $between === null : ! in_array($value, [Pace::LEGAL, Pace::TEAM], true)) {
                    $fail(__('Revisa el horario: la hora de inicio va antes que la de cierre.'));
                }
            }],
            // Con más de estos chats se detiene y sigue cuando quedan los otros; los dos en null: tandas fijas.
            'pace.pause_at' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.Pace::MAX_CHATS],
            'pace.resume_at' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.Pace::MAX_CHATS],
        ];
    }

    private function answer(Campaign $campaign): JsonResponse
    {
        return response()->json(['campaign' => CampaignPresenter::make($campaign->refresh(), true), 'status' => app(PaceStatus::class)->handle($this->current->get(), $campaign)]);
    }

    /** El horario del equipo en palabras, o null si no atiende ningún día. */
    private static function teamHours(Workspace $workspace): ?string
    {
        $hours = AgentAttention::teamHours($workspace, AgentSettings::current($workspace->id));

        return BusinessHours::openDays($hours) === [] ? null : BusinessHours::describe($hours);
    }

    private function find(string $publicId): Campaign
    {
        return Campaign::findByPublicId($publicId) ?? abort(404);
    }
}
