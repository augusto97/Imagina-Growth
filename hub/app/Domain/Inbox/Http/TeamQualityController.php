<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Quality\Jobs\NameOldScores;
use App\Domain\Inbox\Quality\QualityRules;
use App\Domain\Inbox\Quality\ScoreCards;
use App\Domain\Inbox\Quality\ScoreFeedback;
use App\Domain\Inbox\Quality\ScoreSight;
use App\Domain\Inbox\Quality\TeamQuality;
use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «Métricas → Calidad» (0.88.0, docs/diseno/equipo-en-orden.md §7): cómo atiende cada persona, sus chats con la frase que explica la nota,
 * los comentarios y las revisiones.
 *
 * Con `ws.useInbox` cada quien ve los comentarios que le dejaron y, si el dueño lo prendió, lo suyo; con `ws.manageInbox`, a todo el equipo.
 * La nota de otra persona (o la propia, con el ajuste apagado y sin comentario) no existe para quien no administra: 404.
 */
final class TeamQualityController
{
    /** El mismo tope de las fechas propias de Métricas. */
    private const MAX_DAYS = 400;

    public function __construct(private readonly CurrentWorkspace $current, private readonly TeamQuality $quality, private readonly ScoreCards $cards, private readonly ScoreFeedback $feedback) {}

    /** GET inbox/quality?days=7|30|90 o ?from=&to= */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        [$from, $to] = $this->period($request);
        $workspace = $this->current->get();
        $data = $this->quality->overview($workspace, $from, $to, InboxAccess::userId($request), QualityRules::canChange($this->current));
        if ($data['pending'] > 0) {
            NameOldScores::dispatch($workspace->id);
        }

        return response()->json(['data' => $data]);
    }

    /** GET inbox/quality/people/{usr}/chats?days|from&to, topic?, low?, before? */
    public function chats(Request $request, string $user): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        [$from, $to] = $this->period($request);
        $data = $request->validate(['topic' => ['nullable', 'string', 'max:40'], 'low' => ['nullable', 'boolean'], 'before' => ['nullable', 'string', 'max:'.InboxCursor::MAX_LENGTH]]);
        $me = InboxAccess::userId($request);
        $sight = ScoreSight::for($this->current->get(), $me);
        $person = PrefixedId::decode(User::ID_PREFIX, $user);
        abort_if($person === null || (! $sight->manages && ! ($sight->own && $person === $me)), 404);
        $topic = PrefixedId::decode(ConversationTopic::ID_PREFIX, isset($data['topic']) ? (string) $data['topic'] : null);
        abort_if(isset($data['topic']) && $topic === null, 404);

        return response()->json($this->quality->chats($this->current->get(), $person, $from, $to, $me, ['topic' => $topic, 'low' => $request->boolean('low'), 'before' => $data['before'] ?? null]));
    }

    /** GET inbox/quality/comments?before=: los que le dejaron a quien pregunta. */
    public function comments(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['before' => ['nullable', 'string', 'max:'.InboxCursor::MAX_LENGTH]]);

        return response()->json($this->quality->comments($this->current->get(), InboxAccess::userId($request), $data['before'] ?? null));
    }

    public function show(Request $request, string $score): JsonResponse
    {
        return $this->row($request, $this->find($request, $score));
    }

    /** PUT inbox/quality/scores/{acs}/comment {text} */
    public function comment(Request $request, string $score): JsonResponse
    {
        $row = $this->find($request, $score, manage: true);
        $data = $request->validate(['text' => ['required', 'string', 'max:'.ConversationScore::COMMENT_MAX]]);
        $this->feedback->comment($this->current->get(), $row, InboxAccess::userId($request), trim((string) $data['text']));

        return $this->row($request, $row);
    }

    public function uncomment(Request $request, string $score): JsonResponse
    {
        $row = $this->find($request, $score, manage: true);
        $this->feedback->uncomment($this->current->get(), $row);

        return $this->row($request, $row);
    }

    /** PUT inbox/quality/scores/{acs}/reply {text}: solo la persona a la que le dejaron el comentario. */
    public function reply(Request $request, string $score): JsonResponse
    {
        $row = $this->find($request, $score);
        $data = $request->validate(['text' => ['required', 'string', 'max:'.ConversationScore::REPLY_MAX]]);
        $this->feedback->reply($this->current->get(), $row, InboxAccess::userId($request), trim((string) $data['text']));

        return $this->row($request, $row);
    }

    /** PUT inbox/quality/scores/{acs}/counted {counted} */
    public function counted(Request $request, string $score): JsonResponse
    {
        $row = $this->find($request, $score, manage: true);
        $data = $request->validate(['counted' => ['required', 'boolean']]);
        $this->feedback->count($this->current->get(), $row, InboxAccess::userId($request), (bool) $data['counted']);

        return $this->row($request, $row);
    }

    /** POST inbox/quality/scores/{acs}/recheck {note?}: la persona pide que le revisen una nota que ve. */
    public function recheck(Request $request, string $score): JsonResponse
    {
        $row = $this->find($request, $score);
        abort_unless(ScoreSight::for($this->current->get(), InboxAccess::userId($request))->sees($row), 403);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:'.ConversationScore::REPLY_MAX]]);
        $note = trim((string) ($data['note'] ?? ''));
        $this->feedback->recheck($this->current->get(), $row, InboxAccess::userId($request), $note !== '' ? $note : null);

        return $this->row($request, $row);
    }

    /** POST inbox/quality/scores/{acs}/recheck/keep: se revisó y se queda como estaba. */
    public function keep(Request $request, string $score): JsonResponse
    {
        $row = $this->find($request, $score, manage: true);
        $this->feedback->keep($this->current->get(), $row, InboxAccess::userId($request));

        return $this->row($request, $row);
    }

    /** PUT inbox/quality/settings {people_see}: «Que cada persona vea su calidad». Lo decide quien es dueño. */
    public function settings(Request $request, RecordAuditLog $audit): JsonResponse
    {
        abort_unless(QualityRules::canChange($this->current), 403, __('Esto lo cambia quien es dueño del negocio.'));
        $data = $request->validate(['people_see' => ['required', 'boolean']]);
        $workspace = $this->current->get();
        if (QualityRules::peopleSee($workspace) !== (bool) $data['people_see']) {
            QualityRules::save($workspace, (bool) $data['people_see']);
            $audit->handle('inbox.quality_people_see', $workspace, ['people_see' => (bool) $data['people_see']], $workspace->id);
        }

        return response()->json(['data' => ['people_see' => QualityRules::peopleSee($workspace)]]);
    }

    private function find(Request $request, string $publicId, bool $manage = false): ConversationScore
    {
        Gate::authorize($manage ? 'ws.manageInbox' : 'ws.useInbox');
        $score = ConversationScore::findByPublicId($publicId);
        $me = InboxAccess::userId($request);
        abort_if($score === null, 404);
        $sight = ScoreSight::for($this->current->get(), $me);
        $theirs = $score->user_id === $me && ($sight->own || $score->comment !== null);
        abort_unless($sight->manages || $theirs || ($score->comment !== null && $score->commented_by === $me), 404);

        return $score;
    }

    private function row(Request $request, ConversationScore $score): JsonResponse
    {
        return response()->json(['data' => $this->cards->rows($this->current->get(), [$score], InboxAccess::userId($request))[0]]);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} las mismas fechas de Métricas, `to` excluido */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'days' => ['nullable', Rule::in(['7', '30', '90', 7, 30, 90])],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
        ]);
        if (! isset($data['from'], $data['to'])) {
            return [CarbonImmutable::now()->subDays((int) ($data['days'] ?? 30) ?: 30)->startOfDay(), CarbonImmutable::now()->addSecond()];
        }
        $tz = (string) ($this->current->get()->timezone ?: 'America/Bogota');
        [$from, $to] = [CarbonImmutable::parse((string) $data['from'], $tz)->startOfDay(), CarbonImmutable::parse((string) $data['to'], $tz)->startOfDay()->addDay()];
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => __('El periodo puede ser de hasta :days días.', ['days' => self::MAX_DAYS])]);
        }

        return [$from->utc(), $to->utc()];
    }
}
