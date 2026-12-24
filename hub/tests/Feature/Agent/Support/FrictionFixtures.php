<?php

namespace Tests\Feature\Agent\Support;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Actions\GroupAgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;

/** Un negocio con chats en los que la IA no supo qué responder, para probar «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6). */
trait FrictionFixtures
{
    public User $owner;

    public Workspace $ws;

    public string $api;

    public Closure $in;

    public ChannelAccount $account;

    private int $people = 0;

    /** @param array<string, mixed> $settings */
    public function setUpFrictions(array $settings = []): void
    {
        // Miércoles a las 10:00 en Bogotá.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
        Cache::flush();
        app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
        $this->owner = $this->userWith2fa();
        $this->ws = $this->workspaceFor($this->owner);
        $this->api = "/api/w/{$this->ws->publicId()}";
        $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
        ($this->in)(function () use ($settings): void {
            $this->account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active',
                'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]);
            AgentSettings::query()->create($settings + ['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
                'profile' => ['about' => 'Tienda de pinturas en Bogotá.', 'offer' => 'Pinturas, brochas y rodillos.', 'hours' => 'Lunes a sábado de 8 a 6.', 'payment_methods' => 'Nequi y efectivo.',
                    'contact' => 'Calle 14 # 20-30, Bogotá.'],
                'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]);
        });
    }

    /** Un chat de una persona nueva o, con `$contact`, otro chat de esa persona por otro número del negocio. */
    public function chatOf(string $name = 'Laura', ?string $relationship = null, ?Contact $contact = null): Conversation
    {
        return ($this->in)(function () use ($name, $relationship, $contact) {
            $account = $contact === null ? $this->account : ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Otro', 'status' => 'active',
                'external_id' => uniqid('', true)]);
            $contact ??= tap(Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => $name, 'phone' => '+5730011'.str_pad((string) ++$this->people, 5, '0', STR_PAD_LEFT)]),
                fn (Contact $c) => $relationship !== null ? $c->forceFill(['relationship' => $relationship])->save() : null);

            return Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'ai_mode' => 'auto',
                'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now(), 'last_message_at' => now()]);
        });
    }

    public function chatMessage(Conversation $chat, string $direction, string $text, ?string $key = null, string $source = 'inbox'): Message
    {
        return ($this->in)(fn () => Message::query()->create([
            'workspace_id' => $this->ws->id, 'contact_id' => $chat->contact_id, 'channel_account_id' => $chat->channel_account_id, 'conversation_id' => $chat->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid('', true), 'direction' => $direction, 'kind' => 'service', 'source_type' => $source, 'idempotency_key' => $key,
            'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => ['type' => 'text', 'text' => $text],
        ]));
    }

    /**
     * El cliente escribe y la IA atiende ese mensaje.
     *
     * @param  array<string, mixed>  $columns
     * @param  list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>|null}>  $tools  qué consultó: nombre, entrada y lo que volvió
     */
    public function turnIn(Conversation $chat, string $asks, array $columns, array $tools = []): AgentTurn
    {
        $inbound = $this->chatMessage($chat, 'in', $asks);

        return ($this->in)(fn () => AgentTurn::query()->create($columns + ['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'inbound_message_id' => $inbound->id, 'mode' => 'auto',
            'is_test' => false, 'status' => 'replied', 'tool_calls' => array_map(fn (array $t) => ['name' => $t[0], 'input' => $t[1],
                'output' => $t[2] !== null ? json_encode($t[2], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, 'error' => null], $tools)]));
    }

    /** Buscó en lo que sabe, no encontró y se lo dijo al cliente, sin pasar el chat. */
    public function missed(Conversation $chat, string $asks, string $query, string $says = 'No tengo ese dato a la mano; déjame confirmarlo con el equipo.'): AgentTurn
    {
        $turn = $this->turnIn($chat, $asks, [], [['search_knowledge', ['query' => $query], ['found' => false, 'results' => [], 'note' => 'No hay nada sobre esto en la biblioteca.']]]);
        $reply = $this->chatMessage($chat, 'out', $says, 'agent:'.$turn->id);
        ($this->in)(fn () => $turn->forceFill(['reply_message_id' => $reply->id])->save());

        return $turn;
    }

    /** Pasó el chat a una persona, que respondió (o no). */
    public function passed(Conversation $chat, string $asks, ?string $team = null, string $reason = 'needs_person', ?string $query = null, ?string $summary = null): AgentTurn
    {
        $turn = $this->turnIn($chat, $asks, ['status' => 'handoff', 'handoff_reason' => $reason], array_values(array_filter([
            $query !== null ? ['search_knowledge', ['query' => $query], ['found' => false, 'results' => []]] : null,
            ['handoff_to_human', ['reason' => $reason, 'summary' => $summary ?? 'Pregunta algo que no está en la ficha.'], ['ok' => true, 'next' => 'Avisa.']],
        ])));
        if ($team !== null) {
            $this->chatMessage($chat, 'out', $team);
        }

        return $turn;
    }

    /** Se lo preguntó al equipo sin soltar el chat. */
    public function askedTeam(Conversation $chat, string $asks, string $question, ?string $answer = null, bool $reusable = true): AgentTurn
    {
        $turn = $this->turnIn($chat, $asks, [], [['search_knowledge', ['query' => $question], ['found' => false, 'results' => []]], ['ask_team', ['reusable' => $reusable], ['asked' => true]]]);
        ($this->in)(fn () => TeamQuestion::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'contact_id' => $chat->contact_id, 'turn_id' => $turn->id, 'question' => $question,
            'reusable' => $reusable, 'status' => $answer !== null ? 'answered' : 'expired', 'answer' => $answer, 'answered_at' => $answer !== null ? now() : null, 'due_at' => now()->addMinutes(15)]));

        return $turn;
    }

    /** Pidió una cita y no había espacio. */
    public function noSlots(Conversation $chat, BookingService $service, string $asks = '¿Tienen cita el sábado?', ?string $date = null, bool $available = false): AgentTurn
    {
        return $this->turnIn($chat, $asks, [], [['offer_appointment_slots', ['service_id' => $service->publicId(), 'date' => $date, 'part_of_day' => null, 'time' => null],
            ($available ? ['available' => true, 'offered' => 3] : ['available' => false, 'message' => 'No hay horarios libres con eso. Ofrece otro día.']) + ['service' => $service->name, 'payment' => 'none']]]);
    }

    public function service(string $name = 'Corte de cabello'): BookingService
    {
        return ($this->in)(fn () => BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => $name, 'slug' => 's-'.uniqid(), 'duration_min' => 30, 'active' => true]));
    }

    /** Lo que hace cada noche. */
    public function group(): void
    {
        ($this->in)(fn () => app(GroupAgentFrictions::class)->handle($this->ws));
    }

    /** Pasa el día y vuelve a correr. */
    public function nextNight(): void
    {
        $this->travel(1)->days();
        $this->group();
    }

    /** @return list<AgentQuestion> */
    public function questions(): array
    {
        return ($this->in)(fn () => array_values(AgentQuestion::query()->orderBy('id')->get()->all()));
    }

    /** @return array<string, mixed> lo que ve el dueño en «Cómo va» */
    public function frictions(?User $user = null): array
    {
        return $this->actingAs($user ?? $this->owner)->getJson("{$this->api}/agent/frictions")->assertOk()->json();
    }

    /**
     * Un asunto como lo devuelve la IA.
     *
     * @param  list<string>  $signals
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    public function theme(string $name, array $signals, string $question = '', string $situation = '', array $more = []): array
    {
        return $more + ['codigo' => '', 'nombre' => $name, 'pregunta' => $question, 'situacion' => $situation, 'guardar_en' => 'faq', 'campo_ficha' => '', 'senales' => $signals, 'respondidas' => []];
    }
}
