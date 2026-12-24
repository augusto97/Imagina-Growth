<?php

namespace Tests\Feature\Inbox\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Says\AskSays;
use App\Domain\Inbox\Says\Phrase;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\User;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/** Un negocio con chats y con la IA de mentira, para «Si el cliente dice…» (0.93.0, docs/diseno/reglas-y-ritmo.md §3). */
trait SaysFixtures
{
    use MessagingFixtures;

    public const REFUND = 'pide que le devuelvan el dinero';

    public const WHOLESALE = 'pregunta por ventas al por mayor';

    public FakeAiGateway $ai;

    public Closure $in;

    public string $api;

    private int $people = 0;

    public function setUpSays(): void
    {
        $this->setUpMessaging();
        Cache::flush();
        $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota')); // miércoles
        app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
        $this->ai = FakeAiGateway::install();
        $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
        $this->api = "/api/w/{$this->ws->publicId()}";
        Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
    }

    /**
     * El reparto usa estas ideas y manda el chat a esa persona. Es la forma más corta de tenerlas en uso.
     *
     * @param  list<string>  $phrases
     */
    public function useIdeas(array $phrases, ?User $to = null): void
    {
        $settings = (array) ($this->ws->refresh()->settings ?? []);
        $settings['inbox'] = ['auto_assign' => true, 'rules' => array_map(fn (string $p): array => ['when' => ['says' => $p], 'to' => ['user' => ($to ?? $this->owner)->publicId()]], $phrases)];
        $this->ws->forceFill(['settings' => $settings])->save();
        // La revisión de si es delicada (una vez por idea) no es de lo que se prueba aquí.
        DB::table('message_conditions')->where('workspace_id', $this->ws->id)->update(['checked_at' => now()]);
        $this->ai->requests = [];
    }

    /** @param array<string, mixed> $attrs */
    public function chatWith(string $name = 'Laura', array $attrs = [], ?Contact $contact = null): Conversation
    {
        return ($this->in)(function () use ($name, $attrs, $contact) {
            $phone = '+5730022'.str_pad((string) ($contact === null ? ++$this->people : 0), 5, '0', STR_PAD_LEFT);
            $contact ??= Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => $name, 'country' => 'CO', 'phone' => $phone, 'phone_bidx' => BlindIndex::phone($this->ws->id, $phone)]);

            return tap(Conversation::query()->make(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open', 'ai_mode' => 'off',
                'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now(), 'last_message_at' => now(), 'opened_at' => now()]), fn (Conversation $c) => $c->forceFill($attrs)->save());
        });
    }

    /**
     * La persona escribe: queda en su chat como siempre y corre todo lo que corre cuando entra un mensaje.
     *
     * @param  array<string, mixed>  $payload
     */
    public function says(Conversation $chat, ?string $text, array $payload = [], bool $tell = true): Message
    {
        $message = $this->write($chat, 'in', $text, $payload);
        if ($tell) {
            event(new InboundMessageReceived($this->ws->id, $message->id, $chat->id, $chat->contact_id, false));
        }

        return $message->refresh();
    }

    public function answers(Conversation $chat, string $text): Message
    {
        return $this->write($chat, 'out', $text);
    }

    /** @return list<string> lo que se le preguntó a la IA para saber si lo dijo, una entrada por llamada */
    public function asked(): array
    {
        return array_values(array_map(fn (array $r): string => (string) $r['request']->messages[0]['content'],
            array_filter($this->ai->requests, fn (array $r): bool => $r['request']->feature === AskSays::FEATURE)));
    }

    /** La IA dice que el cliente dijo la idea número `$n`, y copia estas palabras. */
    public function aiHears(string $quote, int $n = 1): void
    {
        $this->ai->replyJson(['dice' => [['cita' => $quote, 'idea' => 'f'.$n]]]);
    }

    /** @return list<string> las ideas que quedaron dichas en ese mensaje (el último de los seguidos) */
    public function heard(Message $message): array
    {
        $row = DB::table('message_condition_reads')->where('message_id', $message->id)->first();

        return $row === null ? [] : array_map(strval(...), array_keys((array) json_decode((string) $row->said, true)));
    }

    public static function key(string $phrase): string
    {
        return Phrase::key($phrase);
    }

    /** @param array<string, mixed> $payload */
    private function write(Conversation $chat, string $direction, ?string $text, array $payload = []): Message
    {
        return ($this->in)(fn () => Message::query()->create([
            'workspace_id' => $this->ws->id, 'contact_id' => $chat->contact_id, 'channel_account_id' => $chat->channel_account_id, 'conversation_id' => $chat->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid('', true), 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
            'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => $payload + ['type' => 'text'] + ($text !== null ? ['text' => $text] : []),
        ]));
    }
}
