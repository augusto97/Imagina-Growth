<?php

namespace Tests\Feature\Agent\Support;

use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Sending\DefaultMessageDispatcher;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Closure;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/** Un negocio con WhatsApp oficial y la IA atendiendo, para probar de punta a punta que el agente le pregunta al equipo (0.87.0). */
trait TeamQuestionFixtures
{
    use MessagingFixtures;

    public Closure $in;

    public string $api;

    public FakePushNotifier $push;

    /** @var list<array<string, mixed>> lo que salió por la Cloud API */
    public array $graph = [];

    /** @param array<string, mixed> $settings */
    public function setUpTeamQuestions(array $settings = []): void
    {
        $this->setUpMessaging();
        $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
        $this->api = "/api/w/{$this->ws->publicId()}";
        Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class, RememberConversation::class, LearnFromTeam::class]);
        app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
        $this->push = FakePushNotifier::install();
        Http::fake(['graph.test/*' => function (HttpRequest $request) {
            $this->graph[] = json_decode($request->body(), true);

            return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
        }]);
        ($this->in)(fn () => AgentSettings::query()->create($settings + ['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
            'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    }

    /** El cliente escribe: entra por el webhook de Meta, como en la vida real. */
    public function says(string $text, string $from = '573001234567'): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
            'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]],
            'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
        ], $body)->assertOk();
    }

    /** Un mensaje del cliente que ya entró pero cuyo turno todavía espera: para lo que pasa mientras la IA escribe. */
    public function arrives(string $text): Message
    {
        return ($this->in)(function () use ($text) {
            $chat = Conversation::query()->where('contact_id', $this->contact->id)->sole();
            $m = new Message;
            $m->forceFill([
                'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $chat->channel_account_id, 'conversation_id' => $chat->id,
                'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service',
                'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => $text], 'created_at' => now(),
            ])->save();
            $chat->forceFill(['last_inbound_at' => now(), 'awaiting_since' => $chat->awaiting_since ?? now(), 'window_expires_at' => now()->addDay()])->save();

            return $m;
        });
    }

    /** Lo que le contestó otro asistente conectado al número, como lo guarda `RecordOtherAssistant`. No dice que siga teniendo el chat. */
    public function otherAssistantSays(string $text): Message
    {
        return ($this->in)(function () use ($text) {
            $chat = Conversation::query()->where('contact_id', $this->contact->id)->sole();
            $m = new Message;
            $m->forceFill([
                'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $chat->channel_account_id, 'conversation_id' => $chat->id,
                'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'out', 'kind' => 'service',
                'source_type' => OtherAssistant::SOURCE, 'status' => 'sent', 'payload' => ['type' => 'text', 'text' => $text, 'via' => OtherAssistant::SOURCE], 'created_at' => now(),
            ])->save();

            return $m;
        });
    }

    /** La IA atiende ese mensaje, como lo haría el trabajo que esperaba. */
    public function attend(Message $message): void
    {
        $this->travel(6)->seconds();
        ($this->in)(fn () => (new RunConversationAgent($this->ws->id, (string) $message->conversation_id, $message->id))->handle(app(ConversationAgent::class)));
    }

    /** @return list<string> lo que recibió el cliente */
    public function received(): array
    {
        $messages = array_filter($this->graph, fn (array $m) => in_array($m['type'] ?? null, ['text', 'interactive', 'template'], true));

        return array_values(array_map(fn (array $m) => (string) ($m['text']['body'] ?? $m['interactive']['body']['text'] ?? 'plantilla:'.($m['template']['name'] ?? '')), $messages));
    }

    /** El envío revienta la primera vez, como si la base o la cola se cayeran a mitad de camino. */
    public function sendingBreaksOnce(): void
    {
        app()->instance(MessageDispatcher::class, new class(app(DefaultMessageDispatcher::class)) implements MessageDispatcher
        {
            private bool $broken = true;

            public function __construct(private readonly MessageDispatcher $real) {}

            public function dispatch(OutboundMessage $message): DispatchResult
            {
                if ($this->broken) {
                    $this->broken = false;
                    throw new RuntimeException('Se cayó a mitad de camino.');
                }

                return $this->real->dispatch($message);
            }
        });
    }

    public function chat(): Conversation
    {
        return ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->sole());
    }

    /** @return array<string, mixed> los datos de `ask_team` */
    public static function ask(string $question = '¿Hay talla 38 en la sede norte?', ?string $about = null, ?array $options = null, bool $reusable = false): array
    {
        return ['question' => $question, 'about' => $about, 'options' => $options, 'reusable' => $reusable];
    }

    public function question(): TeamQuestion
    {
        return ($this->in)(fn () => TeamQuestion::query()->orderByDesc('id')->firstOrFail());
    }

    /** Alguien más del equipo que atiende la bandeja. */
    public function teammate(WorkspaceRole $role = WorkspaceRole::Agent, string $name = 'Pedro'): User
    {
        $user = $this->addMember($this->ws, $role);
        $user->forceFill(['name' => $name])->save();

        return $user;
    }

    /** El chat queda a su nombre: un asesor solo ve los suyos. */
    public function giveChatTo(User $user): void
    {
        ($this->in)(fn () => Conversation::query()->whereKey($this->chat()->id)->update(['assignee_id' => $user->id]));
    }

    /** @param array<string, mixed> $body */
    public function answer(TeamQuestion $question, array|string $body, ?User $as = null): TestResponse
    {
        $chat = ($this->in)(fn () => Conversation::query()->findOrFail($question->conversation_id));

        return $this->actingAs($as ?? $this->owner)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/ai-question/{$question->publicId()}/answer",
            is_string($body) ? ['answer' => $body] : $body);
    }
}
