<?php

declare(strict_types=1);

namespace Tests\Feature\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use Closure;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** «Le pregunta a tu equipo» antes de hacer algo (0.90.0): una acción que lo pide, el sistema donde se hace y quien la autoriza. */
trait TeamApprovalFixtures
{
    use TeamQuestionFixtures;

    /** @var list<array<string, mixed>> lo que llegó al sistema del negocio */
    public array $erp = [];

    /** Qué contesta el sistema: por defecto, que quedó. */
    public ?Closure $erpSays = null;

    /** @param array<string, mixed> $settings */
    public function setUpTeamApprovals(array $settings = []): void
    {
        $this->setUpTeamQuestions($settings);
        Http::fake(['erp.test/*' => function (HttpRequest $request) {
            $this->erp[] = (array) json_decode($request->body(), true) + ['key' => $request->header('Idempotency-Key')[0] ?? null];

            return $this->erpSays !== null ? ($this->erpSays)($request) : Http::response(['reserva' => 'R-15', 'cupos' => 3], 201);
        }]);
    }

    /** @param array<string, mixed> $overrides */
    public function teamAction(array $overrides = []): AgentAction
    {
        return ($this->in)(fn () => AgentAction::query()->create($overrides + [
            'workspace_id' => $this->ws->id, 'key' => 'reservar', 'name' => 'Reservar un cupo', 'kind' => 'write', 'permission' => 'team', 'when' => 'Cuando la persona quiera un cupo y diga el día.',
            'fields' => [['key' => 'dia', 'label' => 'Día', 'type' => 'string', 'required' => true, 'from_customer' => false],
                ['key' => 'personas', 'label' => 'Personas', 'type' => 'integer', 'required' => false, 'from_customer' => false]],
            'request' => ['method' => 'POST', 'url' => 'https://erp.test/reservas', 'headers' => [], 'body' => '{"dia": "{{dia}}", "personas": "{{personas}}"}'],
            'response_fields' => [['path' => 'reserva', 'label' => 'Reserva']], 'done_template' => null,
            'confirm_template' => 'Voy a reservar tu cupo para el {{dia}}. ¿Confirmas?', 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0,
        ]));
    }

    /**
     * El cliente pide algo, la IA lo quiere hacer y se lo pide al equipo.
     *
     * @param  array<string, mixed>  $data
     */
    public function wants(array $data = ['dia' => 'viernes', 'personas' => 2], string $says = 'Quiero un cupo para el viernes, somos 2', string $reply = 'Déjame confirmar ese cupo con el equipo y te cuento por aquí.'): TeamQuestion
    {
        FakeAiGateway::install()->callTool('action_reservar', $data)->reply($reply);
        $this->says($says);

        return $this->question();
    }

    /** El cliente toca un botón o una opción de la lista que le llegó. */
    public function taps(string $id, string $title = 'Esta', string $from = '573001234567'): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
            'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]],
            'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'interactive',
                'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]]]],
        ]]]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
        ], $body)->assertOk();
    }

    /** @param array<string, mixed> $body */
    public function allow(TeamQuestion $q, array $body = [], ?User $as = null): TestResponse
    {
        return $this->decide($q, 'allow', $body, $as);
    }

    public function deny(TeamQuestion $q, ?string $why = null, ?User $as = null): TestResponse
    {
        return $this->decide($q, 'deny', $why !== null ? ['why' => $why] : [], $as);
    }

    public function fresh(TeamQuestion $q): TeamQuestion
    {
        return ($this->in)(fn () => TeamQuestion::query()->findOrFail($q->id));
    }

    public function lastTurn(): AgentTurn
    {
        return ($this->in)(fn () => AgentTurn::query()->orderByDesc('id')->firstOrFail());
    }

    /** Lo que la última respuesta recibió de sus herramientas. */
    public function told(): string
    {
        return (string) json_encode($this->lastTurn()->tool_calls, JSON_UNESCAPED_UNICODE);
    }

    /** @return list<AgentActionRun> */
    public function runs(): array
    {
        return ($this->in)(fn () => array_values(AgentActionRun::query()->orderBy('id')->get()->all()));
    }

    public function tellAgain(TeamQuestion $q): void
    {
        ($this->in)(fn () => (new TellTeamAnswer($this->ws->id, $q->id))->handle(app(SalesAgent::class)));
    }

    /** @param array<string, mixed> $body */
    private function decide(TeamQuestion $q, string $what, array $body, ?User $as): TestResponse
    {
        $chat = ($this->in)(fn () => Conversation::query()->findOrFail($q->conversation_id));

        return $this->actingAs($as ?? $this->owner)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/ai-question/{$q->publicId()}/{$what}", $body);
    }
}
