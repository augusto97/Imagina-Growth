<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Http;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Onboarding\Actions\ApplyAgentSetup;
use App\Domain\Onboarding\Actions\StartAgent;
use App\Domain\Onboarding\Jobs\LearnAgentSetupJob;
use App\Domain\Onboarding\Queries\OnboardingState;
use App\Domain\Onboarding\Queries\TryChat;
use App\Domain\Onboarding\Support\AgentDraft;
use App\Domain\Onboarding\Support\AgentSetupStatus;
use App\Domain\Onboarding\Support\AgentTemplates;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Los pasos del agente en el asistente (0.15.0, docs/diseno/enfoque-v3.md §5). Ver cómo va: quien usa la bandeja;
 * aprender, guardar y prenderlo: quien administra la bandeja (`manageInbox`), con el agente en el plan.
 *
 * - `GET onboarding/agent/learn`: cómo va «Tu agente aprende» y la propuesta (AgentSetupStatus).
 * - `POST onboarding/agent/learn`: lee la web y los chats en la cola `ai` (LearnAgentSetupJob).
 * - `GET|PUT onboarding/agent/draft`: lo que la persona escribió y todavía no guarda (AgentDraft, 0.81.0).
 * - `POST onboarding/agent/apply`: guarda lo aprobado (ApplyAgentSetup) y suelta su borrador.
 * - `POST onboarding/agent/start {when, follow_up?, publish?}`: lo deja atendiendo (StartAgent) y, si se pide, retomando a quien
 *   deja de responder (0.73.0). Con `publish` (0.89.0) publica antes lo que espera en el borrador: así queda atendiendo con lo
 *   que dejó su oficio.
 * - `GET onboarding/agent/live?since=`: el chat de prueba desde el celular, en vivo (TryChat, 0.20.0). Sin `since`
 *   responde la hora del servidor para usarla en las siguientes preguntas (el reloj del navegador puede estar corrido).
 */
final class OnboardingAgentController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly OnboardingState $state, private readonly Entitlements $entitlements) {}

    public function status(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(['learn' => AgentSetupStatus::get($this->current->get()->id)]);
    }

    public function learn(): JsonResponse
    {
        $this->authorizeAgent();
        $ws = $this->current->get();
        $status = AgentSetupStatus::get($ws->id);
        if (($status['status'] ?? null) !== 'running') {
            $status = ['status' => 'running', 'started_at' => now()->toIso8601String()];
            AgentSetupStatus::put($ws->id, $status);
            LearnAgentSetupJob::dispatch($ws->id);
        }

        return response()->json(['learn' => AgentSetupStatus::get($ws->id)], 202);
    }

    /** GET onboarding/agent/draft: el borrador de esta persona, o null. */
    public function draft(Request $request): JsonResponse
    {
        $this->authorizeAgent();

        return response()->json(['draft' => AgentDraft::get($this->current->get()->id, (string) $this->user($request)?->getKey())]);
    }

    /** PUT onboarding/agent/draft: reemplaza el borrador completo; vacío, lo borra. */
    public function saveDraft(Request $request): JsonResponse
    {
        $this->authorizeAgent();
        $data = $request->validate([
            'template' => ['sometimes', 'nullable', Rule::in(AgentTemplates::keys())],
            'profile' => ['sometimes', 'array:'.implode(',', AgentSettings::PROFILE_KEYS)],
            'profile.*.text' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'profile.*.base' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'faq_off' => ['sometimes', 'array', 'max:30'],
            'faq_off.*' => ['string', 'max:300'],
            'answers' => ['sometimes', 'array', 'max:30'],
            'answers.*.question' => ['required', 'string', 'max:300'],
            'answers.*.answer' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        if (($user = $this->user($request)) !== null) {
            AgentDraft::put($this->current->get()->id, $user->id, $data);
        }

        return response()->json(null, 204);
    }

    public function apply(Request $request, ApplyAgentSetup $apply): JsonResponse
    {
        $this->authorizeAgent();
        $data = $request->validate([
            'template' => ['sometimes', 'nullable', Rule::in(AgentTemplates::keys())],
            'profile' => ['sometimes', 'array'],
            'profile.*' => ['nullable', 'string', 'max:30000'],
            'faqs' => ['sometimes', 'array', 'max:30'],
            'faqs.*.question' => ['required', 'string', 'max:300'],
            'faqs.*.answer' => ['required', 'string', 'max:2000'],
            'questions' => ['sometimes', 'array', 'max:10'],
            'questions.*.text' => ['required', 'string', 'max:300'],
            'questions.*.key' => ['sometimes', 'nullable', Rule::in(AgentSettings::PROFILE_KEYS)],
        ]);
        $user = $this->user($request);
        $result = $apply->handle($this->current->get(), $data, $user?->id);
        if ($user !== null) {
            AgentDraft::forget($this->current->get()->id, $user->id);
        }

        return response()->json(['result' => $result, 'onboarding' => $this->state->handle($this->current->get(), $user)]);
    }

    public function start(Request $request, StartAgent $start): JsonResponse
    {
        $this->authorizeAgent();
        $data = $request->validate(['when' => ['required', Rule::in(AgentSettings::WHEN)], 'follow_up' => ['sometimes', 'boolean'], 'publish' => ['sometimes', 'boolean']]);
        $user = $this->user($request);
        $settings = $start->handle($this->current->get(), (string) $data['when'], $user?->id, isset($data['follow_up']) ? (bool) $data['follow_up'] : null, $request->boolean('publish'));

        return response()->json([
            'agent' => ['enabled' => (bool) $settings->enabled, 'mode' => $settings->default_mode, 'when' => $settings->attentionRules()['when'],
                'follow_up' => $settings->followUpRules()['enabled']],
            'onboarding' => $this->state->handle($this->current->get(), $user),
        ]);
    }

    public function live(Request $request, TryChat $chat): JsonResponse
    {
        $this->authorizeAgent();
        $data = $request->validate(['since' => ['sometimes', 'nullable', 'date']]);
        $now = CarbonImmutable::now();
        $since = is_string($data['since'] ?? null) ? CarbonImmutable::parse($data['since'])->min($now) : $now;
        $user = $this->user($request);

        return response()->json([
            'since' => $since->toIso8601String(),
            'chat' => $chat->handle($this->current->get(), (string) $user?->getKey(), Gate::allows('ws.viewAllContacts'), $since),
        ]);
    }

    private function authorizeAgent(): void
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        abort_unless($this->entitlements->allows($ws, 'inbox') && $this->entitlements->allows($ws, 'ai_agent'), 403, __('El agente con IA no está en tu plan.'));
    }

    private function user(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
