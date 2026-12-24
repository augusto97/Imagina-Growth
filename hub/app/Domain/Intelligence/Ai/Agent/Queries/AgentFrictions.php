<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Queries;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Agent\Data\FrictionRow;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionSignals;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6): **el único lugar que cuenta** los chats en los que el agente se quedó sin
 * respuesta por cada asunto. De noche `GroupAgentFrictions` deja en cada turno por qué fue (`ai_agent_turns.friction_id`); aquí se cuentan los
 * chats distintos de los últimos `DAYS` días, solo de clientes, en una consulta agrupada y sin leer mensajes. Por eso la cifra es la misma en
 * «Cómo va», «Para hoy», «Te pregunta» y «Ver los chats», y cuadra sola al borrar a una persona, unir contactos o purgar lo viejo.
 *
 * Corre con el espacio de trabajo activo.
 */
final class AgentFrictions
{
    public const DAYS = 30;

    /** Con menos chats no se muestra: puede ser casualidad. */
    public const MIN = 3;

    /** Renglones de la tarjeta. */
    public const ROWS = 3;

    /** Chats por página en «Ver los chats». */
    public const PER_PAGE = 30;

    /** Antes de estos días es pronto para decir si la respuesta sirvió. */
    public const EARLY_DAYS = 7;

    /** Hasta cuándo se cuenta cómo le fue a una respuesta. */
    public const TOLD_DAYS = 60;

    private const KNOWS = 'bandeja/agente?seccion=conocimiento';

    /** La hoja de una pregunta en «Cómo va»: contestarla, probarla o ver qué se le enseñó. */
    private const SHEET = 'bandeja/agente?seccion=resumen&freno=';

    /**
     * Todos los que se muestran, del que más cuesta al que menos: primero la acción que falla (hasta revisarla, la IA no puede hacerlo) y después
     * por chats.
     *
     * @return list<FrictionRow>
     */
    public function rows(string $workspaceId): array
    {
        $counts = $this->counts($workspaceId);
        $rows = [];
        $questions = $counts === [] ? new EloquentCollection : AgentQuestion::query()->whereIn('id', array_keys($counts))->get();
        $answered = $this->answered($workspaceId, $questions);
        foreach ($questions as $question) {
            $count = $counts[$question->id];
            if ($question->status === 'pending' && $count['chats'] >= self::MIN) {
                $rows[] = new FrictionRow($question->publicId(), FrictionRow::UNKNOWN, $count['chats'], $count['passed'] === $count['chats'], $question, to: self::sheet($question));
            } elseif (($answered[$question->id]['state'] ?? '') === 'again') {
                $rows[] = new FrictionRow($question->publicId(), FrictionRow::AGAIN, $answered[$question->id]['recent'], false, $question, to: self::sheet($question), since: $question->answered_at?->toIso8601String());
            }
        }
        $left = array_diff_key($counts, $questions->keyBy('id')->all());
        foreach ($left === [] ? [] : BookingService::query()->whereIn('id', array_keys($left))->where('active', true)->get(['id', 'name']) as $service) {
            if ($left[$service->id]['people'] >= self::MIN) {
                $rows[] = new FrictionRow($service->publicId(), FrictionRow::SLOTS, $left[$service->id]['people'], name: $service->name, to: 'agenda?pestana=personas&servicio='.$service->publicId());
            }
        }
        usort($rows, fn (FrictionRow $a, FrictionRow $b): int => [$b->count, $a->id] <=> [$a->count, $b->id]);

        return [...$this->actions($workspaceId), ...$rows];
    }

    /**
     * Lo que ya se contestó y cómo le ha ido, lo último primero: periodos del mismo largo antes y después.
     *
     * @return list<array{question: AgentQuestion, state: 'early'|'better'|'quiet'|'flat', days: int, before: int, after: int}>
     */
    public function results(string $workspaceId): array
    {
        $recent = AgentQuestion::query()->where('workspace_id', $workspaceId)->where('status', 'answered')->where('answered_at', '>=', now()->subDays(self::TOLD_DAYS))
            ->orderByDesc('answered_at')->limit(50)->get();
        $out = [];
        foreach ($this->answered($workspaceId, $recent) as $told) {
            // Solo lo que de verdad frenaba cuando se contestó, y que no vuelve a salir arriba.
            if ($told['state'] !== 'again' && $told['was'] >= self::MIN) {
                $out[] = ['question' => $told['question'], 'state' => $told['state'], 'days' => min($told['days'], self::DAYS), 'before' => $told['before'], 'after' => $told['after']];
            }
        }
        usort($out, fn (array $a, array $b): int => $b['question']->answered_at <=> $a['question']->answered_at);

        return array_slice($out, 0, self::ROWS);
    }

    /**
     * En cuántos chats se quedó sin saber cada pregunta (los últimos `DAYS` días, desde `MIN`), para ordenar y marcar «Te pregunta».
     *
     * @return array<string, int> por `ai_agent_questions.id`
     */
    public function chatsByQuestion(string $workspaceId): array
    {
        return array_filter(array_map(fn (array $c): int => $c['chats'], $this->counts($workspaceId)), fn (int $chats): bool => $chats >= self::MIN);
    }

    /**
     * Los chats de un renglón, lo más reciente primero: los mismos que se contaron, con lo que hace falta para decir de qué son.
     *
     * @param  EloquentBuilder<Conversation>|null  $visible  los que puede abrir esa persona (`VisibleTurns::chats`); null, todos
     * @return array{kind: string, theme: string|null, label: string|null, name: string|null, total: int, visible: int, data: list<array<string, mixed>>}|null null si no existe
     */
    public function chats(string $workspaceId, string $publicId, ?EloquentBuilder $visible, int $page): ?array
    {
        $question = AgentQuestion::findByPublicId($publicId);
        $service = $question === null ? BookingService::findByPublicId($publicId) : null;
        if ($question === null && $service === null) {
            return null;
        }
        $taught = $question?->status === 'answered' && $question->answered_at !== null;
        // Una persona con dos chats pidió la cita una vez.
        $by = $service !== null ? 'c.contact_id' : 't.conversation_id';
        $base = $this->turns($workspaceId)->where('t.friction_id', $question !== null ? $question->id : (string) $service?->id)->where('t.created_at', '>=', now()->subDays(self::DAYS))
            // Lo que ya contestó: los que siguieron quedando sin respuesta desde entonces.
            ->when($taught, fn (Builder $q) => $q->where('t.created_at', '>', $question?->answered_at));
        $seen = (clone $base)->when($visible !== null, fn (Builder $q) => $q->whereIn('t.conversation_id', $visible));
        $total = (int) $base->distinct()->count($by);
        $rows = array_values((clone $seen)->groupBy($by)->selectRaw('MAX(t.id) AS turn')->orderByDesc('turn')->forPage($page, self::PER_PAGE)->pluck('turn')->map(fn ($id): string => (string) $id)->all());

        return [
            'kind' => $service !== null ? FrictionRow::SLOTS : ($taught ? FrictionRow::AGAIN : FrictionRow::UNKNOWN), 'theme' => $question?->theme,
            'label' => $question !== null ? FrictionRow::label($question) : null, 'name' => $service?->name,
            'total' => $total, 'visible' => $visible === null ? $total : (int) $seen->distinct()->count($by), 'data' => $this->describe($rows, $service !== null),
        ];
    }

    /**
     * Los turnos de unos chats de este asunto, del más nuevo al más viejo y uno por chat, para probar la respuesta con lo que preguntaron.
     *
     * @return list<string> IDs de turno
     */
    public function latestTurns(string $workspaceId, AgentQuestion $question, int $limit): array
    {
        return array_values($this->turns($workspaceId)->where('t.friction_id', $question->id)->groupBy('t.conversation_id')
            ->selectRaw('MAX(t.id) AS turn')->orderByDesc('turn')->limit($limit)->pluck('turn')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * La cuenta de cada asunto, en una consulta sobre el índice `ai_agent_turns_friction_index`.
     *
     * @return array<string, array{chats: int, people: int, passed: int}>
     */
    private function counts(string $workspaceId): array
    {
        $out = [];
        foreach ($this->turns($workspaceId)->where('t.friction_id', '>', FrictionSignals::WAITING)->where('t.created_at', '>=', now()->subDays(self::DAYS))->groupBy('t.friction_id')
            ->selectRaw("t.friction_id, COUNT(DISTINCT t.conversation_id) AS chats, COUNT(DISTINCT c.contact_id) AS people, COUNT(DISTINCT CASE WHEN t.status = 'handoff' THEN t.conversation_id END) AS passed")
            ->get() as $row) {
            $out[(string) $row->friction_id] = ['chats' => (int) $row->chats, 'people' => (int) $row->people, 'passed' => (int) $row->passed];
        }

        return $out;
    }

    /** Los turnos de clientes con su chat; los del equipo, proveedores y conocidos no cuentan. */
    private function turns(string $workspaceId): Builder
    {
        $query = DB::table('ai_agent_turns as t')->join('conversations as c', 'c.id', '=', 't.conversation_id')->where('t.workspace_id', $workspaceId);

        return ContactRelationship::onlyBusiness($query, 'c.contact_id');
    }

    /**
     * Cuántos chats eran antes y cuántos van después de contestarla, con periodos del mismo largo: como mucho `DAYS` días, los que lleva contestada
     * y la mitad de lo que se guardan los turnos.
     *
     * @param  EloquentCollection<int, AgentQuestion>  $questions
     * @return array<string, array{question: AgentQuestion, state: 'early'|'better'|'quiet'|'flat'|'again', days: int, was: int, before: int, after: int, recent: int}>
     */
    private function answered(string $workspaceId, EloquentCollection $questions): array
    {
        // Lo que dejó para su equipo o descartó no se vuelve a contar.
        $questions = $questions->filter(fn (AgentQuestion $q): bool => $q->status === 'answered' && $q->saved_as !== 'handoff' && $q->answered_at !== null)->keyBy('id');
        if ($questions->isEmpty()) {
            return [];
        }
        $now = CarbonImmutable::now();
        // Los turnos se guardan un tiempo: si es corto, lo de antes de contestar ya no está completo.
        $longest = min(self::DAYS, max(1, intdiv((int) config('igr.retention.ai_agent_turns', 180), 2))) * 86400;
        $window = 'LEAST(?, GREATEST(3600, TIMESTAMPDIFF(SECOND, q.answered_at, ?))) SECOND';
        $chat = 'THEN t.conversation_id END)';
        $counts = $this->turns($workspaceId)->join('ai_agent_questions as q', 'q.id', '=', 't.friction_id')->whereIn('t.friction_id', $questions->keys()->all())
            ->where('t.created_at', '>=', $now->subDays(self::DAYS + self::TOLD_DAYS))->groupBy('t.friction_id')
            ->selectRaw("t.friction_id, COUNT(DISTINCT CASE WHEN t.created_at <= q.answered_at AND t.created_at > q.answered_at - INTERVAL ? DAY $chat AS was", [self::DAYS])
            ->selectRaw("COUNT(DISTINCT CASE WHEN t.created_at <= q.answered_at AND t.created_at > q.answered_at - INTERVAL $window $chat AS before_same", [$longest, $now])
            ->selectRaw("COUNT(DISTINCT CASE WHEN t.created_at > q.answered_at AND t.created_at <= q.answered_at + INTERVAL $window $chat AS after_same", [$longest, $now])
            ->selectRaw("COUNT(DISTINCT CASE WHEN t.created_at > q.answered_at AND t.created_at >= ? $chat AS recent", [$now->subDays(self::DAYS)])
            ->get()->keyBy('friction_id');
        $out = [];
        foreach ($questions as $id => $question) {
            $row = $counts->get($id);
            $days = (int) $question->answered_at?->diffInDays($now, true);
            [$was, $before, $after, $recent] = [(int) ($row->was ?? 0), (int) ($row->before_same ?? 0), (int) ($row->after_same ?? 0), (int) ($row->recent ?? 0)];
            $state = match (true) {
                $days < self::EARLY_DAYS => 'early',
                $recent >= self::MIN && $recent * 2 >= $before => 'again',
                $before === 0 && $after === 0 => 'quiet',
                $after * 2 <= $before => 'better',
                default => 'flat',
            };
            $out[(string) $id] = ['question' => $question, 'state' => $state, 'days' => $days, 'was' => $was, 'before' => $before, 'after' => $after, 'recent' => $recent];
        }

        return $out;
    }

    /** Dónde se contesta, se prueba y se ve qué se le enseñó. */
    public static function sheet(AgentQuestion $question): string
    {
        return self::SHEET.$question->publicId();
    }

    /** Dónde quedó lo que se contestó, para corregirlo. */
    public static function whereItIs(AgentQuestion $question): string
    {
        return match (true) {
            $question->saved_as === 'faq' && $question->result_id !== null => self::KNOWS.'&fuente=kns_'.$question->result_id,
            in_array($question->saved_as, ['lesson', 'handoff'], true) => self::KNOWS.'&parte=reglas',
            default => self::KNOWS,
        };
    }

    /** @return list<FrictionRow> las acciones propias que fallan (0.87.0), con los chats que ya las necesitaron desde entonces */
    private function actions(string $workspaceId): array
    {
        $actions = AgentAction::query()->where('status', 'active')->whereNotNull('down_since')->orderBy('down_since')->limit(self::ROWS)->get();
        if ($actions->isEmpty()) {
            return [];
        }
        $needed = DB::table('ai_agent_action_runs as r')->join('ai_agent_actions as a', 'a.id', '=', 'r.action_id')->where('r.workspace_id', $workspaceId)->whereIn('r.action_id', $actions->modelKeys())
            ->where('r.is_test', false)->where('r.status', 'failed')->whereNotNull('r.conversation_id')->whereRaw('r.created_at >= a.down_since - INTERVAL 1 DAY')
            ->groupBy('r.action_id')->selectRaw('r.action_id, COUNT(DISTINCT r.conversation_id) AS chats')->pluck('chats', 'action_id');

        return array_values($actions->map(fn (AgentAction $a): FrictionRow => new FrictionRow($a->publicId(), FrictionRow::ACTION, (int) ($needed[$a->id] ?? 0), name: $a->name,
            to: 'bandeja/agente?seccion=atiende&parte=acciones', since: $a->down_since?->toIso8601String()))->all());
    }

    /**
     * Quién era, qué preguntó y qué pasó, sin una consulta por renglón.
     *
     * @param  list<string>  $turnIds
     * @return list<array<string, mixed>>
     */
    private function describe(array $turnIds, bool $slots): array
    {
        $turns = $turnIds === [] ? new EloquentCollection : AgentTurn::query()->whereIn('id', $turnIds)->orderByDesc('id')
            ->get(['id', 'conversation_id', 'inbound_message_id', 'status', 'validation', 'created_at', ...($slots ? ['tool_calls'] : [])]);
        if ($turns->isEmpty()) {
            return [];
        }
        $chats = Conversation::query()->whereIn('id', $turns->pluck('conversation_id'))->get(['id', 'contact_id', 'channel_account_id'])->keyBy('id');
        $people = Contact::query()->whereIn('id', $chats->pluck('contact_id')->unique()->values())->get()->keyBy('id');
        $channels = ChannelAccount::query()->whereIn('id', $chats->pluck('channel_account_id')->unique()->values())->get(['id', 'channel'])->keyBy('id');
        $texts = Message::query()->whereIn('id', $turns->pluck('inbound_message_id')->filter())->get(['id', 'payload', 'direction'])->keyBy('id');

        return array_values($turns->map(function (AgentTurn $turn) use ($chats, $people, $channels, $texts, $slots): array {
            $chat = $chats->get((string) $turn->conversation_id);
            $person = $people->get((string) $chat?->contact_id);
            $message = $texts->get((string) $turn->inbound_message_id);
            $asked = $message !== null ? trim((string) preg_replace('/\s+/u', ' ', SharedContent::describe((array) $message->payload))) : '';

            return [
                'chat' => $chat?->publicId(), 'name' => $person !== null ? InboxQuery::name($person, $channels->get((string) $chat?->channel_account_id)?->channel) : __('Sin nombre'),
                'asked' => mb_strlen($asked) > 200 ? mb_substr($asked, 0, 199).'…' : $asked, 'at' => $turn->created_at?->toIso8601String(),
                'how' => match (true) {
                    $slots => 'slots', $turn->status === 'handoff' => 'passed', (($turn->validation ?? [])['team_questions'] ?? []) !== [] => 'asked', default => 'missed',
                },
                'wanted' => $slots ? self::wantedDay($turn) : null,
            ];
        })->all());
    }

    /** El día que pidió la cita, si lo dijo. */
    private static function wantedDay(AgentTurn $turn): ?string
    {
        $date = null;
        foreach (FrictionSignals::calls($turn) as [$tool, $in]) {
            $date = $tool === 'offer_appointment_slots' && is_string($in['date'] ?? null) ? $in['date'] : $date;
        }

        return $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }
}
