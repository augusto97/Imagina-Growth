<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Quality\ScorePeople;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Support\ConversationTopics;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistantWords;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Califica un tramo de un chat (0.18.0, función `conversation_quality`, económica; inteligencia.md §6.15). Se llama
 * cuando el chat se cerró o lleva `igr-ai.quality.quiet_hours` en calma (`igr:agent:score`). La IA lee el tramo sin datos
 * personales (sin correos, teléfonos ni el nombre del cliente) y devuelve una nota de 1 a 5 con su motivo en una línea,
 * si se resolvió (la IA sola, con el equipo o sin resolver), el sentimiento del cliente, el tema (reutiliza los que ya
 * hay), el mensaje donde se torció y el que mejor explica la nota (0.88.0: su número, nunca la frase escrita por ella). El
 * resultado de negocio (venta, cita o lead) sale de los datos, nunca de la IA, y de quién es la nota también (`ScorePeople`).
 *
 * Nunca califica a familia, amigos, equipo ni proveedores (`ContactRelationship`), respeta el tope mensual
 * (`agent_scores` del plan o `igr-ai.quality.monthly_scores`) y el gasto va a `ai_usage`. Una nota baja
 * (`ConversationScore::LOW`) queda en «Por revisar» → «Experiencia».
 */
final class ScoreConversation
{
    public const FEATURE = 'conversation_quality';

    private const RESOLUTIONS = ['ia' => 'ai', 'equipo' => 'team', 'sin_resolver' => 'unresolved'];

    private const SENTIMENTS = ['positivo' => 'positive', 'neutral' => 'neutral', 'negativo' => 'negative'];

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers, private readonly Entitlements $entitlements) {}

    /** El tope de calificaciones del mes para este espacio de trabajo. */
    public function monthlyCap(Workspace $workspace): int
    {
        return $this->entitlements->limit($workspace, 'agent_scores') ?? (int) config('igr-ai.quality.monthly_scores', 2000);
    }

    /** Cuántas puede calificar todavía este mes (UTC). */
    public function remaining(Workspace $workspace): int
    {
        $used = ConversationScore::query()->where('workspace_id', $workspace->id)->where('scored_at', '>=', Carbon::now()->startOfMonth())->count();

        return max(0, $this->monthlyCap($workspace) - $used);
    }

    /** La clave que deja un chat sin calificar mientras no cambie (no se reintenta en bucle). */
    public static function skipKey(string $workspaceId, string $conversationId): string
    {
        return 'ws:'.$workspaceId.':agent:score:skip:'.$conversationId;
    }

    /**
     * No volver a intentar este chat hasta que tenga un mensaje nuevo (o pasen `$hours`): no había nada que calificar o la
     * IA no dio una respuesta útil.
     */
    public static function skip(Conversation $conversation, int $hours = 6): void
    {
        Cache::put(self::skipKey($conversation->workspace_id, $conversation->id), self::mark($conversation->last_message_at), $hours * 3600);
    }

    /** ¿Se dejó de lado este chat y no ha cambiado desde entonces? */
    public static function skipped(string $workspaceId, string $conversationId, mixed $lastMessageAt): bool
    {
        return Cache::get(self::skipKey($workspaceId, $conversationId)) === self::mark($lastMessageAt);
    }

    private static function mark(mixed $at): string
    {
        return $at === null || $at === '' ? '-' : (string) Carbon::parse($at)->getTimestamp();
    }

    /**
     * La calificación nueva del tramo, o null si no había nada que calificar, el chat no es de un cliente, se llegó al
     * tope o la IA no respondió.
     */
    public function handle(Workspace $workspace, Conversation $conversation): ?ConversationScore
    {
        if ($this->remaining($workspace) <= 0 || ! ContactRelationship::contactIsBusiness($conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null)) {
            return null;
        }
        $previous = ConversationScore::query()->where('conversation_id', $conversation->id)->where('latest', true)->first();
        $from = $previous?->window_until;
        $rows = Message::query()->where('conversation_id', $conversation->id)
            ->when($from !== null, fn ($q) => $q->where('created_at', '>', $from))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(max(4, (int) config('igr-ai.quality.transcript_messages', 40)))->get()->reverse()->values();
        // Lo que contestó otro asistente (0.87.0) se lee, pero no se califica: si solo contestó él, no hay nada que medir.
        if (! $rows->contains('direction', 'in') || ! $rows->contains(fn (Message $m): bool => $m->direction === 'out' && ! OtherAssistantWords::wrote($m))) {
            self::skip($conversation, 24);

            return null;
        }

        // Quién escribió cada saliente: la IA (evento `message` con actor `ai` o el turno que lo envió) o el equipo.
        $ids = array_map(fn (Message $m) => $m->publicId(), $rows->all());
        $byAi = array_flip(array_map('strval', ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')->where('actor', 'ai')
            ->where('created_at', '>=', $rows->first()->created_at ?? Carbon::now())->get(['data'])
            ->map(fn (ConversationEvent $e) => (string) ($e->data['message'] ?? ''))->filter(fn (string $id) => in_array($id, $ids, true))->all()));
        foreach (AgentTurn::query()->where('conversation_id', $conversation->id)->whereIn('reply_message_id', $rows->modelKeys())->pluck('reply_message_id') as $id) {
            $byAi[PrefixedId::encode(Message::ID_PREFIX, (string) $id)] = true;
        }
        $handoff = AgentTurn::query()->where('conversation_id', $conversation->id)->where('is_test', false)->where('status', 'handoff')
            ->where('created_at', '>=', $rows->first()->created_at ?? Carbon::now())->exists();

        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        $lines = [];
        $numbered = [];
        $aiInvolved = false;
        $teamInvolved = false;
        foreach ($rows as $m) {
            $text = trim(SharedContent::forAi((array) $m->payload));
            if ($text === '') {
                continue;
            }
            $text = PiiScrubber::chat($text, $contact);
            $ai = $m->direction === 'out' && isset($byAi[$m->publicId()]);
            $other = OtherAssistantWords::wrote($m);
            $aiInvolved = $aiInvolved || $ai;
            $teamInvolved = $teamInvolved || ($m->direction === 'out' && ! $ai && ! $other);
            $numbered[count($numbered) + 1] = $m->id;
            $who = match (true) {
                $m->direction === 'in' => 'Cliente',
                $other => OtherAssistantWords::SPEAKER,
                default => $ai ? 'Asistente IA' : 'Equipo',
            };
            $lines[] = '['.count($numbered).'] '.$who.': '.mb_substr($text, 0, 600);
        }
        if ($lines === []) {
            self::skip($conversation, 24);

            return null;
        }
        // Lo más reciente manda: si el tramo es largo, se recortan las primeras líneas.
        $max = (int) config('igr-ai.quality.transcript_chars', 6000);
        while (count($lines) > 2 && mb_strlen(implode("\n", $lines)) > $max) {
            array_shift($lines);
            // Lo que no lee no lo puede señalar.
            $numbered = array_slice($numbered, 1, null, true);
        }
        $transcript = implode("\n", $lines).($handoff ? "\n(El asistente IA pasó el chat al equipo.)" : '')
            .($rows->contains(OtherAssistantWords::wrote(...)) ? "\n(Lo de «Otro asistente» lo escribió una herramienta ajena al negocio: no lo califiques.)" : '');
        $topics = ConversationTopics::names($workspace->id, (int) config('igr-ai.quality.max_topics', 60));
        $prompt = ($topics !== [] ? "# Temas que ya usa el negocio (reutiliza uno si encaja)\n- ".implode("\n- ", $topics)."\n\n" : '')
            ."# Conversación\n".$transcript;

        try {
            $result = $this->ai->generate(AiRequest::ask($workspace->id, self::FEATURE, self::system(), $prompt, self::schema()));
        } catch (AiUnavailable) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $json = $result->json;
        if ($result->refused() || ! is_array($json) || ! is_numeric($json['nota'] ?? null)) {
            self::skip($conversation);

            return null;
        }
        $reason = mb_substr(trim((string) PiiScrubber::scrub((string) ($json['motivo'] ?? ''))), 0, ConversationScore::REASON_MAX);
        if ($reason !== '' && ! $this->numbers->validate($reason, [$transcript])->ok()) {
            $reason = '';
        }
        $resolution = self::RESOLUTIONS[(string) ($json['resolucion'] ?? '')] ?? 'unresolved';
        // Lo que dice la IA se ajusta a quién respondió de verdad. Lo que quedó en un caso (0.94.0) está en manos del equipo, como un chat que le pasó.
        $toTeam = $handoff || SupportCase::query()->where('conversation_id', $conversation->id)->endedChat(CarbonImmutable::instance($rows->first()->created_at ?? Carbon::now()))->exists();
        if ($resolution === 'ai' && ! $aiInvolved) {
            $resolution = 'team';
        } elseif ($resolution === 'team' && ! $teamInvolved && ! $toTeam) {
            $resolution = 'ai';
        } elseif ($resolution === 'ai' && $toTeam) {
            $resolution = 'team';
        }
        $flagged = is_numeric($json['mensaje'] ?? null) ? ($numbered[(int) $json['mensaje']] ?? null) : null;
        // La frase que explica la nota (0.88.0) es un mensaje de ese chat; lo que escribió otro asistente no dice nada del equipo.
        $phrase = is_numeric($json['frase'] ?? null) ? ($numbered[(int) $json['frase']] ?? null) : null;
        $evidence = $phrase !== null && ! OtherAssistantWords::wrote($rows->firstOrFail('id', $phrase)) ? $phrase : null;
        $topic = ConversationTopics::resolve($workspace->id, (string) ($json['tema'] ?? ''));
        $start = $rows->first()->created_at ?? Carbon::now();
        $until = $rows->last()->created_at ?? Carbon::now();
        [$outcome, $value] = self::outcome($conversation, array_values(array_map('strval', $rows->where('direction', 'out')->modelKeys())), $start);
        $score = max(1, min(5, (int) $json['nota']));

        // Varios agentes (0.23.0): la nota es del agente del último turno real del tramo (null = el principal o sin IA).
        $agentId = AgentTurn::query()->where('conversation_id', $conversation->id)->where('is_test', false)->where('created_at', '>=', $start)
            ->where('status', '!=', 'transferred')->orderByDesc('id')->value('ai_agent_id');

        $saved = DB::transaction(function () use ($workspace, $conversation, $score, $reason, $resolution, $json, $topic, $flagged, $evidence, $outcome, $value, $aiInvolved, $rows, $start, $until, $agentId): ConversationScore {
            ConversationScore::query()->where('conversation_id', $conversation->id)->where('latest', true)->update(['latest' => false]);

            $new = ConversationScore::query()->create([
                'workspace_id' => $workspace->id, 'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'latest' => true,
                'score' => $score, 'reason' => $reason !== '' ? $reason : null, 'resolution' => $resolution,
                'sentiment' => self::SENTIMENTS[(string) ($json['sentimiento'] ?? '')] ?? 'neutral', 'topic_id' => $topic?->id,
                'flagged_message_id' => $flagged, 'evidence_message_id' => $evidence, 'outcome' => $outcome, 'outcome_value_ws' => $value, 'ai_involved' => $aiInvolved,
                'messages' => $rows->count(), 'window_from' => $start, 'window_until' => $until, 'source' => 'ai',
                'review_status' => $score <= ConversationScore::LOW ? 'pending' : null, 'scored_at' => Carbon::now(),
                'ai_agent_id' => $agentId !== null ? (string) $agentId : null,
            ]);
            ScorePeople::complete($workspace->id, [$new->id]);

            return $new->refresh();
        });
        // La calificación y el tema del chat cambian los grupos según los chats (0.32.0, K5).
        SegmentSignals::chatChanged($workspace->id, $conversation->contact_id);

        return $saved;
    }

    /**
     * Lo que dejó el tramo según los datos: una venta (pedido pagado de un carrito que armó el agente en este chat, de un
     * mensaje del chat al que se le atribuyó, o que el cliente pagó desde que empezó el tramo), si no una cita, si no un lead.
     *
     * @param  list<string>  $outIds  los salientes del tramo
     * @return array{0: string|null, 1: string|null}
     */
    public static function outcome(Conversation $conversation, array $outIds, CarbonInterface $from): array
    {
        $carts = DB::table('ai_agent_turns')->where('conversation_id', $conversation->id)->where('is_test', false)->whereNotNull('cart_id')
            ->where('created_at', '>=', $from)->pluck('cart_id')->all();
        $orders = DB::table('orders')->where('workspace_id', $conversation->workspace_id)->whereNotNull('paid_at')->where('status', '<>', 'trash')
            ->where(function ($q) use ($conversation, $outIds, $carts, $from): void {
                $q->whereIn('id', DB::table('carts')->whereIn('id', $carts !== [] ? $carts : ['-'])->whereNotNull('recovered_order_id')->select('recovered_order_id'))
                    ->orWhereIn('attributed_message_id', $outIds !== [] ? $outIds : ['-']);
                if ($conversation->contact_id !== null) {
                    $q->orWhere(fn ($w) => $w->where('contact_id', $conversation->contact_id)->where('paid_at', '>=', $from));
                }
            })->selectRaw('COUNT(*) as n, COALESCE(SUM(total_ws), 0) as total')->first();
        if ($orders !== null && (int) $orders->n > 0) {
            return ['sale', number_format((float) $orders->total, 2, '.', '')];
        }
        if ($conversation->contact_id === null) {
            return [null, null];
        }
        $booking = DB::table('appointments')->where('workspace_id', $conversation->workspace_id)->where('contact_id', $conversation->contact_id)
            ->where('created_at', '>=', $from)->where('status', '!=', 'cancelled')->exists();
        if ($booking) {
            return ['booking', null];
        }
        $lead = DB::table('leads')->where('workspace_id', $conversation->workspace_id)->where('contact_id', $conversation->contact_id)
            ->where('created_at', '>=', $from)->selectRaw('COUNT(*) as n, MAX(value_ws) as v')->first();

        return $lead !== null && (int) $lead->n > 0 ? ['lead', $lead->v !== null ? number_format((float) $lead->v, 2, '.', '') : null] : [null, null];
    }

    public static function system(): string
    {
        return <<<'TXT'
Calificas la atención de un chat de un negocio en LATAM: lo que escribió un cliente y lo que le respondieron el asistente IA y el equipo. Cada mensaje tiene su número entre corchetes.

Devuelve:
- nota: de 1 a 5. 5: el cliente obtuvo lo que buscaba, rápido y con buen trato. 4: bien con algún detalle. 3: a medias. 2: mal (respuesta equivocada, inventada, fría o que no resolvió). 1: muy mal (el cliente se fue molesto, se le prometió algo indebido o se le ignoró).
- motivo: una línea (hasta 25 palabras) que explica la nota con lo que pasó, en español neutro, sin nombres ni datos del cliente.
- resolucion: «ia» si el asistente IA lo resolvió solo, «equipo» si lo resolvió el equipo (o el asistente se lo pasó), «sin_resolver» si quedó pendiente o el cliente se fue sin respuesta útil.
- sentimiento: cómo terminó el cliente: «positivo», «neutral» o «negativo».
- tema: de qué se trató, en 2 a 4 palabras del negocio («Costo del envío», «Cambio de talla»). Si uno de los temas que ya usa el negocio encaja, escríbelo igual.
- mensaje: el número del mensaje donde la atención se torció (una respuesta equivocada, fría o que no ayudó); 0 si no hubo.
- frase: el número del mensaje que mejor explica la nota, sea buena o mala. Si contestó el equipo, escoge de preferencia uno del equipo; si lo que la explica es lo que dijo el cliente, el del cliente. 0 si ninguno la explica por sí solo.

No inventes cifras: usa solo las que aparecen en la conversación. Juzga lo que está escrito, no lo que se quiso decir.
TXT;
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'nota' => ['type' => 'integer'],
                'motivo' => ['type' => 'string'],
                'resolucion' => ['type' => 'string', 'enum' => array_keys(self::RESOLUTIONS)],
                'sentimiento' => ['type' => 'string', 'enum' => array_keys(self::SENTIMENTS)],
                'tema' => ['type' => 'string'],
                'mensaje' => ['type' => 'integer'],
                'frase' => ['type' => 'integer'],
            ],
            'required' => ['nota', 'motivo', 'resolucion', 'sentimiento', 'tema', 'mensaje', 'frase'],
            'additionalProperties' => false,
        ];
    }
}
