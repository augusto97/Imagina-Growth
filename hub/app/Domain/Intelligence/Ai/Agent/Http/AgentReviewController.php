<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentPerformance;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentToday;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Http\KnowledgeController;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Revisión del agente: turnos, marcados, traspasos y ventas (M11, inteligencia.md §6.7). Desde 0.10.0 también el
 * desempeño del estudio (`performance`) y «Corregir y enseñar» (`teach`): la respuesta correcta queda en la biblioteca
 * del agente como pregunta frecuente y la usa desde el siguiente mensaje.
 *
 * Quién ve qué (0.42.0): sin `ws.viewAllContacts`, la revisión, el detalle y la marca de un turno son solo los de los
 * chats que esa persona ve en la bandeja (`InboxQuery::visible`, la misma puerta de `InboxAccess`), más las pruebas del
 * agente sin chat («Pruébalo en vivo», sin datos de clientes); lo de otros chats no aparece y el detalle es 404.
 */
final class AgentReviewController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly InboxQuery $inbox) {}

    public function index(Request $request, MoneyGenerated $money): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $data = $request->validate([
            'days' => ['nullable', 'integer', 'between:1,90'],
            'filter' => ['nullable', Rule::in(['all', 'flagged', 'handoff', 'replied', 'suggested', 'test'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $since = now()->subDays((int) ($data['days'] ?? 30));
        $base = AgentTurn::query()->where('created_at', '>=', $since);
        if (! InboxAccess::seesAll()) {
            $chats = $this->visibleChats($request);
            $base->where(fn ($q) => $q->whereIn('conversation_id', $chats)->orWhere(fn ($t) => $t->where('is_test', true)->whereNull('conversation_id')));
        }
        $live = (clone $base)->where('is_test', false)->where('status', '!=', 'superseded');
        $total = (clone $live)->count();
        $byStatus = (clone $live)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($v) => (int) $v)->all();
        $conversations = (clone $live)->whereNotNull('conversation_id')->distinct()->count('conversation_id');
        $handoffConversations = (clone $live)->where('status', 'handoff')->whereNotNull('conversation_id')->distinct()->count('conversation_id');
        // Lo que vendió la IA (0.26.1, E10): la misma cifra del Inicio, del «Resumen» y de la bandeja.
        $sales = $money->aiSales($ws, CarbonImmutable::instance($since), CarbonImmutable::now()->addSecond());

        $filter = $data['filter'] ?? 'all';
        $list = (clone $base)->when($filter === 'test', fn ($q) => $q->where('is_test', true), fn ($q) => $q->where('is_test', false))
            ->when($filter === 'flagged', fn ($q) => $q->where(fn ($w) => $w->where('flagged', true)->orWhere('review_status', 'wrong')))
            ->when(in_array($filter, ['handoff', 'replied', 'suggested'], true), fn ($q) => $q->where('status', $filter))
            // Un turno superado (la persona escribió otra vez y el siguiente respondió todo junto) no es una respuesta.
            ->when($filter === 'all', fn ($q) => $q->where('status', '!=', 'superseded'))
            ->orderByDesc('created_at')->paginate(25, ['*'], 'page', (int) ($data['page'] ?? 1));
        $contactNames = $this->contactNames(array_values(array_unique(array_filter(array_map(fn (AgentTurn $t) => (string) $t->conversation_id, $list->items())))));

        return response()->json([
            'summary' => [
                'turns' => $total, 'replied' => $byStatus['replied'] ?? 0, 'suggested' => $byStatus['suggested'] ?? 0,
                'handoff' => $byStatus['handoff'] ?? 0, 'blocked' => $byStatus['blocked'] ?? 0, 'failed' => $byStatus['failed'] ?? 0,
                'conversations' => $conversations, 'handoff_rate' => $conversations > 0 ? round($handoffConversations / $conversations, 4) : null,
                'flagged' => (clone $live)->where(fn ($w) => $w->where('flagged', true)->orWhere('review_status', 'wrong'))->count(),
                'orders' => $sales['orders'], 'revenue' => $sales['revenue'],
                'currency' => $ws->currency, 'days' => (int) ($data['days'] ?? 30),
            ],
            'data' => array_map(fn (AgentTurn $t) => self::row($t, $contactNames), $list->items()),
            'meta' => ['page' => $list->currentPage(), 'last_page' => $list->lastPage(), 'total' => $list->total()],
        ]);
    }

    /** GET agent/performance?days=7|30|90 */
    public function performance(Request $request, AgentPerformance $performance): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        // Varios agentes (0.23.0): `agent` (clave o `main`) filtra; `by_agent` reparte por agente.
        $input = $request->validate(['days' => ['nullable', 'integer', Rule::in([7, 30, 90])], 'agent' => ['nullable', 'string', 'regex:'.AgentProfile::KEY]]);
        $data = $performance->handle($this->current->get(), (int) ($input['days'] ?? 30), is_string($input['agent'] ?? null) ? $input['agent'] : null);
        // El costo de la IA solo lo ve quien administra la bandeja.
        if (! Gate::allows('ws.manageInbox')) {
            $data['cost_usd'] = null;
        }

        return response()->json($data);
    }

    /**
     * GET agent/today: «Lo de hoy» arriba del estudio (0.32.0, C5): los chats que atendió la IA, los que esperan a una
     * persona (los que esta persona ve, el número de la bandeja), lo que vendió la IA y si es la primera vez del agente.
     */
    public function today(Request $request, AgentToday $today): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json($today->handle($this->current->get(), (string) $request->user()?->getAuthIdentifier(), Gate::allows('ws.viewAllContacts')));
    }

    /**
     * POST agent/turns/{turn}/teach {kind?, question?, answer}: lo que debió responder queda en «Lo que sabe» como pregunta
     * frecuente (la pregunta, por defecto, es el mensaje del cliente) y el turno queda marcado como corregido. Con
     * `kind = lesson` (0.12.0) es cómo debe responder: queda en «Lo que aprendió» como lección activa.
     */
    public function teach(Request $request, string $turn, SaveKnowledgeSource $save, KnowledgeLimits $limits, RecordAuditLog $audit, SaveAgentLesson $lessons): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $t = AgentTurn::findByPublicId($turn) ?? abort(404);
        $kind = $request->validate(['kind' => ['nullable', Rule::in(['faq', 'lesson'])]])['kind'] ?? 'faq';
        if ($kind === 'lesson') {
            $data = $request->validate(['answer' => ['required', 'string', 'max:'.AgentLesson::MAX_CHARS]]);
            $user = (string) $request->user()?->getAuthIdentifier();
            $example = array_filter(['customer' => self::customerText($t), 'ai' => self::replyText($t)]);
            $lesson = $lessons->create($ws->id, (string) $data['answer'], 'active', 'correction', null, $t->id, $t->conversation_id, $example !== [] ? $example : null, $user);
            $validation = (array) ($t->validation ?? []);
            $validation['taught_lesson'] = $lesson->publicId();
            $validation['lesson'] = $lesson->publicId();
            $t->forceFill(['review_status' => 'wrong', 'flagged' => true, 'reviewed_by' => $user, 'validation' => $validation])->save();
            $audit->handle('agent.taught', null, ['turn' => $t->publicId(), 'lesson' => $lesson->publicId()], $ws->id, null, $user);

            return response()->json(['id' => $t->publicId(), 'review_status' => $t->review_status, 'lesson' => AgentLessonController::present($lesson, true)], 201);
        }
        $data = $request->validate(['question' => ['nullable', 'string', 'max:500'], 'answer' => ['required', 'string', 'max:5000']]);
        $question = trim((string) ($data['question'] ?? '')) ?: (self::customerText($t) ?? '');
        if ($question === '') {
            throw ValidationException::withMessages(['question' => __('Escribe la pregunta del cliente que debe saber responder.')]);
        }
        if (! $limits->canAddSources($ws)) {
            throw ValidationException::withMessages(['answer' => KnowledgeController::sourcesLimitMessage($limits->maxSources($ws))]);
        }
        $source = $save->create($ws, 'faq', ['question' => mb_substr($question, 0, 500), 'body' => trim((string) $data['answer'])], null, (string) $request->user()?->getAuthIdentifier());
        $validation = (array) ($t->validation ?? []);
        $validation['taught_source'] = $source->publicId();
        $t->forceFill(['review_status' => 'wrong', 'flagged' => true, 'reviewed_by' => $request->user()?->getAuthIdentifier(), 'validation' => $validation])->save();
        $audit->handle('agent.taught', null, ['turn' => $t->publicId(), 'source' => $source->publicId()], $ws->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['id' => $t->publicId(), 'review_status' => $t->review_status, 'source' => ['id' => $source->publicId(), 'question' => $question]], 201);
    }

    /** La pregunta frecuente que se creó al corregir este turno, si la hay. */
    private static function taughtSource(AgentTurn $t): ?string
    {
        $source = ((array) ($t->validation ?? []))['taught_source'] ?? null;

        return is_string($source) ? $source : null;
    }

    /** La lección que se creó al corregir este turno (0.12.0), si la hay. */
    private static function taughtLesson(AgentTurn $t): ?string
    {
        $lesson = ((array) ($t->validation ?? []))['taught_lesson'] ?? null;

        return is_string($lesson) ? $lesson : null;
    }

    /** Lo que respondió el agente: el mensaje que envió o la sugerencia. */
    public static function replyText(AgentTurn $t): ?string
    {
        $message = $t->reply_message_id !== null ? Message::query()->find($t->reply_message_id) : null;
        $text = $message !== null ? trim((string) (((array) $message->payload)['text'] ?? '')) : trim((string) ($t->suggestion ?? ''));

        return $text !== '' ? $text : null;
    }

    /** El mensaje del cliente que atendió el turno (para proponerlo como pregunta al enseñar). */
    public static function customerText(AgentTurn $t): ?string
    {
        $message = $t->inbound_message_id !== null ? Message::query()->find($t->inbound_message_id) : null;
        $text = $message !== null ? trim((string) (((array) $message->payload)['text'] ?? '')) : '';

        return $text !== '' ? mb_substr($text, 0, 500) : null;
    }

    public function show(Request $request, string $turn): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $t = $this->visibleTurn($request, $turn);
        $names = $this->contactNames($t->conversation_id !== null ? [$t->conversation_id] : []);
        $validation = $t->validation;
        $admin = (bool) ($request->user()?->getAttributes()['is_platform_admin'] ?? false);
        // El detalle técnico de Anthropic y el costo solo para el administrador de la plataforma (0.5.1, 0.6.0).
        if (is_array($validation) && ! $admin) {
            unset($validation['error_detail']);
        }

        return response()->json(self::row($t, $names) + [
            'suggestion' => $t->suggestion, 'tool_calls' => $t->tool_calls ?? [], 'validation' => $validation,
            // Lo que preguntó el cliente y lo que respondió el agente, para «Corregir y enseñar» (0.10.0).
            'customer_text' => self::customerText($t), 'reply_text' => self::replyText($t),
            'taught_source' => self::taughtSource($t), 'taught_lesson' => self::taughtLesson($t),
            'tokens_in' => $t->tokens_in, 'tokens_out' => $t->tokens_out, 'tokens_cached' => $t->tokens_cached,
            'cost_usd' => $admin && $t->cost_usd !== null ? (float) $t->cost_usd : null,
        ]);
    }

    public function review(Request $request, string $turn): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $t = $this->visibleTurn($request, $turn);
        $data = $request->validate(['review_status' => ['required', Rule::in(['ok', 'wrong', 'needs_fix'])]]);
        $t->forceFill(['review_status' => $data['review_status'], 'reviewed_by' => $request->user()?->getAuthIdentifier(), 'flagged' => $data['review_status'] !== 'ok' ? true : $t->flagged])->save();

        return response()->json(['id' => $t->publicId(), 'review_status' => $t->review_status, 'flagged' => $t->flagged]);
    }

    /**
     * Un turno que esta persona puede ver: con `ws.viewAllContacts` cualquiera; si no, los de sus chats y las pruebas
     * del agente sin chat (404).
     */
    private function visibleTurn(Request $request, string $turn): AgentTurn
    {
        $t = AgentTurn::findByPublicId($turn) ?? abort(404);
        if (! InboxAccess::seesAll()) {
            $visible = $t->conversation_id === null
                ? (bool) $t->is_test
                : $this->visibleChats($request)->whereKey($t->conversation_id)->exists();
            abort_unless($visible, 404);
        }

        return $t;
    }

    /**
     * Los chats que esta persona ve en la bandeja (sin `ws.viewAllContacts`), como subconsulta de IDs.
     *
     * @return Builder<Conversation>
     */
    private function visibleChats(Request $request): Builder
    {
        return $this->inbox->visible(Conversation::query()->select('id'), InboxAccess::userId($request), false);
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private static function row(AgentTurn $t, array $names): array
    {
        return [
            'id' => $t->publicId(), 'created_at' => $t->created_at?->toIso8601String(), 'mode' => $t->mode, 'status' => $t->status,
            'is_test' => $t->is_test, 'handoff_reason' => $t->handoff_reason, 'flagged' => $t->flagged, 'review_status' => $t->review_status,
            'conversation_id' => $t->conversation_id !== null ? 'cnv_'.$t->conversation_id : null,
            'contact_name' => $t->conversation_id !== null ? ($names[$t->conversation_id] ?? null) : null,
            'tools' => array_values(array_unique(array_map(fn ($c) => (string) ($c['name'] ?? ''), (array) ($t->tool_calls ?? [])))),
            'validation_ok' => (bool) (($t->validation ?? [])['ok'] ?? true), 'has_cart' => $t->cart_id !== null, 'latency_ms' => $t->latency_ms,
        ];
    }

    /**
     * @param  list<string>  $conversationIds
     * @return array<string, string>
     */
    private function contactNames(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }
        $contacts = Conversation::query()->whereIn('id', $conversationIds)->pluck('contact_id', 'id');
        $names = Contact::query()->whereIn('id', $contacts->filter()->values())->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn (Contact $c) => [$c->id => trim(((string) $c->first_name).' '.mb_substr((string) $c->last_name, 0, 1)) ?: '—']);

        return $contacts->map(fn ($cid) => $names[$cid] ?? '—')->all();
    }
}
