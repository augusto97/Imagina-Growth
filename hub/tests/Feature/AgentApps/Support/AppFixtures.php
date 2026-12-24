<?php

declare(strict_types=1);

namespace Tests\Feature\AgentApps\Support;

use App\Domain\AgentApps\Actions\ConnectApp;
use App\Domain\AgentApps\Actions\SetAppTool;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Support\AppLink;
use App\Domain\AgentApps\Testing\FakeMcpServer;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Notices\Models\Notice;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/**
 * Un negocio con su agente respondiendo por WhatsApp y otra app conectada con su enlace (`FakeMcpServer`), por el mismo camino que recorre una
 * persona: se conecta, se lee lo que sabe hacer y se prende lo que haga falta.
 */
trait AppFixtures
{
    use MessagingFixtures;

    /** @var list<array<string, mixed>> lo que salió por WhatsApp */
    public array $sent = [];

    public string $api = '';

    /** @param  list<class-string>  $queued  trabajos que no se hacen solos en la prueba */
    public function setUpApps(array $queued = []): void
    {
        $this->setUpMessaging();
        $this->api = "/api/w/{$this->ws->publicId()}";
        Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class, RememberConversation::class, LearnFromTeam::class, ...$queued]);
        app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
        Http::fake(['graph.test/*' => function (HttpRequest $request) {
            $this->sent[] = json_decode($request->body(), true);

            return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
        }]);
        $this->inWs(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
            'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public function inWs(callable $do): mixed
    {
        return app(CurrentWorkspace::class)->run($this->ws, $do);
    }

    public function connectApp(FakeMcpServer $server, ?string $key = null, ?string $service = null, ?string $header = null): AgentApp
    {
        $app = $this->inWs(fn () => app(ConnectApp::class)->handle($this->ws, AppLink::read($server->url, $service, $key, $header), $this->owner->id));
        expect($app)->toBeInstanceOf(AgentApp::class);

        return $app;
    }

    /** @param  array<string, mixed>  $input */
    public function turnOn(AgentApp $app, string $tool, array $input = []): AgentAction
    {
        return $this->inWs(function () use ($app, $tool, $input): AgentAction {
            $seen = $app->refresh()->tool($tool);

            return app(SetAppTool::class)->on($this->ws, $app, $input + ['tool' => $tool, 'seen' => $seen['hash'] ?? '', 'name' => $seen['title'] ?? $tool,
                'when' => 'Cuando la persona lo pida.', 'kind' => 'read', 'permission' => 'alone'], $this->owner->id);
        });
    }

    public function customerSays(string $text): void
    {
        $this->webhook(['type' => 'text', 'text' => ['body' => $text]]);
    }

    public function customerTaps(string $id): void
    {
        $this->webhook(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => 'Sí, confirmar']]]);
    }

    /** Lo último que salió por WhatsApp. */
    public function lastSent(): string
    {
        $out = end($this->sent) ?: [];

        return (string) ($out['text']['body'] ?? $out['interactive']['body']['text'] ?? '');
    }

    /** Lo que la última respuesta recibió de sus herramientas. */
    public function aiWasTold(): string
    {
        $calls = (array) $this->inWs(fn () => AgentTurn::query()->orderByDesc('id')->first())?->tool_calls;

        return implode("\n", array_map(fn (array $c): string => $c['name'].': '.(is_string($c['output']) ? $c['output'] : json_encode($c['output'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $calls));
    }

    /** @return list<array{kind: string, title: string, body: string|null, url: string|null}> los avisos de sus apps que le llegaron al dueño, en orden */
    public function appNotices(): array
    {
        return $this->inWs(fn () => Notice::query()->where('user_id', $this->owner->id)->where('kind', 'like', 'agent.app_%')->orderBy('id')->get()
            ->map(fn (Notice $n): array => ['kind' => $n->kind, 'title' => $n->title, 'body' => $n->body, 'url' => $n->url])->all());
    }

    public function lastRun(): ?AgentActionRun
    {
        return $this->inWs(fn () => AgentActionRun::query()->orderByDesc('id')->first());
    }

    /** @param  array<string, mixed>  $message */
    private function webhook(array $message): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
            'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
            'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp()] + $message],
        ]]]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret')], $body)->assertOk();
    }
}
