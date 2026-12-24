<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Actions\ScoreConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Intelligence\Ai\Agent\Queries\ConversationQuality;
use App\Domain\Intelligence\Ai\Agent\Support\ConversationTopics;
use App\Domain\Intelligence\Ai\Agent\Support\QualityTrends;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * La calidad de los chats (0.18.0, inteligencia.md §6.15): «Desempeño» (nota con su tendencia, lo que resolvió la IA, la
 * distribución, los peores chats y los temas), «Qué cambió esta semana» y «Por revisar» → «Experiencia» (los chats con
 * nota baja y el mensaje donde se torció, para enseñar una regla, convertir en procedimiento, guardar como caso de
 * prueba o descartar). Ver: `ws.useInbox`; «Experiencia» y unir temas: `ws.manageInbox`. Rutas en routes/api/agent.php.
 */
final class AgentQualityController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function index(Request $request, ConversationQuality $quality, ScoreConversation $score, AiGateway $ai): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        // Varios agentes (0.23.0): `agent` (clave o `main`) filtra; `by_agent` reparte por agente.
        $data = $request->validate(['days' => ['nullable', 'integer', Rule::in([7, 30, 90])], 'agent' => ['nullable', 'string', 'regex:'.AgentProfile::KEY]]);
        $days = (int) ($data['days'] ?? 30);
        $overview = $quality->overview($ws->id, $days, self::user($request), Gate::allows('ws.viewAllContacts'), is_string($data['agent'] ?? null) ? $data['agent'] : null);

        return response()->json([
            'overview' => $overview,
            'by_agent' => $overview['by_agent'],
            'topics' => $quality->topics($ws->id),
            'settings' => AgentSettings::current($ws->id)->qualityRules(),
            'usage' => ['month' => $score->monthlyCap($ws) - $score->remaining($ws), 'cap' => $score->monthlyCap($ws)],
            'ai_available' => $ai->available($ws->id),
            'can_manage' => Gate::allows('ws.manageInbox'),
        ]);
    }

    /** «Qué cambió esta semana»: la IA lo escribe una vez al día con las cifras de la semana (o la plantilla sin IA). */
    public function trends(QualityTrends $trends): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $week = $trends->week($ws->id, (string) $ws->currency);

        return response()->json(['text' => $week['text'], 'source' => $week['source']]);
    }

    /** «Por revisar» → «Experiencia»: los chats con nota baja que nadie ha revisado, con el mensaje donde se torció. */
    public function review(ConversationQuality $quality): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        // Una nota que no cuenta (0.88.0) no deja nada que enseñar.
        $pending = fn () => ConversationScore::query()->counted()->where('review_status', 'pending')->where('latest', true);
        $scores = $pending()->orderByDesc('scored_at')->limit(30)->get();
        $flagged = Message::query()->whereIn('id', $scores->pluck('flagged_message_id')->filter()->all())->get()->keyBy('id');
        $rows = $quality->present(array_values($scores->all()));
        foreach ($scores->values() as $i => $s) {
            $m = $s->flagged_message_id !== null ? $flagged->get($s->flagged_message_id) : null;
            $rows[$i]['flagged'] = $m !== null ? [
                'id' => $m->publicId(), 'direction' => $m->direction,
                'text' => mb_substr((string) PiiScrubber::scrub(SharedContent::describe((array) $m->payload)), 0, 600),
                'at' => $m->created_at?->toIso8601String(),
            ] : null;
        }

        return response()->json(['items' => $rows, 'counts' => ['pending' => $pending()->count()]]);
    }

    /**
     * Lo que se hizo con un chat de «Experiencia»: se enseñó una regla, se convirtió en procedimiento, se guardó como caso
     * de prueba o se descartó. Las acciones mismas van por sus rutas (lecciones, procedimientos, casos de prueba).
     */
    public function resolve(Request $request, string $score, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(['action' => ['required', Rule::in(['taught', 'procedure', 'test_case', 'dismissed'])]]);
        $model = ConversationScore::findByPublicId($score) ?? abort(404);
        $model->forceFill(['review_status' => $data['action'], 'reviewed_by' => self::user($request), 'reviewed_at' => Carbon::now()])->save();
        $audit->handle('agent.experience_reviewed', null, ['score' => $model->publicId(), 'action' => $data['action']], $model->workspace_id, null, self::user($request));

        return response()->json(['id' => $model->publicId(), 'review_status' => $model->review_status]);
    }

    /** Unir un tema con otro: sus chats pasan al otro y el nombre queda como alias. */
    public function mergeTopic(Request $request, string $topic, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(['into' => ['required', 'string', 'max:40']]);
        $from = ConversationTopic::findByPublicId($topic) ?? abort(404);
        $into = ConversationTopic::findByPublicId((string) $data['into']) ?? abort(404);
        $into = ConversationTopics::live($into);
        abort_if($from->merged_into_id !== null || $from->id === $into->id, 422, __('Elige otro tema para unirlo.'));
        ConversationTopics::merge($from, $into);
        $audit->handle('agent.topic_merged', null, ['from' => $from->publicId(), 'into' => $into->publicId()], $from->workspace_id, null, self::user($request));

        return response()->json(['topic' => ['id' => $into->publicId(), 'name' => $into->name]]);
    }

    private static function user(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
