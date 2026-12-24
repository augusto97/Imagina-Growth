<?php

namespace Tests\Feature\Flows\Support;

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/** Automatizaciones «Cuando algo no pasa» para las pruebas (0.93.0): un negocio colombiano, un miércoles a las 10:00. */
trait WaitingFlows
{
    use FlowFixtures;

    public FakeMessageDispatcher $sent;

    /** @var list<string> quienes tienen la bandeja abierta: siguen ahí mientras pasa el tiempo */
    public array $online = [];

    /** `$real`: con el despachador de verdad, para probar cuándo sale cada mensaje. */
    public function waitingWorld(string $at = '2026-11-18 10:00:00', bool $real = false): void
    {
        $this->flowWorld();
        if (! $real) {
            $this->sent = FakeMessageDispatcher::install();
        }
        $this->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function inside(callable $fn): mixed
    {
        return app(CurrentWorkspace::class)->run($this->ws, $fn);
    }

    /** @return array<string, mixed> */
    public function watchOf(string $moment, int $value, string $unit, array $settings = [], bool $hours = false): array
    {
        return ['type' => 'watch', 'moment' => $moment, 'for' => ['value' => $value, 'unit' => $unit], 'business_hours' => $hours, 'settings' => $settings];
    }

    /** Prendida, con estos pasos en cadena (sin pasos, espera nueve días para que se vea quién entró). */
    public function waitingFlow(array $trigger, array $nodes = [], array $attrs = [], ?bool $onlyNew = null): Flow
    {
        return $this->inside(function () use ($trigger, $nodes, $attrs, $onlyNew) {
            $flow = app(SaveFlow::class)->handle(null, $attrs + ['name' => 'Algo no pasa', 'trigger' => $trigger, 'graph' => self::chain($nodes === [] ? [self::waitStep(9, 'days')] : $nodes)])['flow'];
            app(PublishFlow::class)->handle($flow);
            app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE, onlyNew: $onlyNew);

            return $flow->refresh();
        });
    }

    /** @return array<string, mixed> */
    public static function chain(array $nodes): array
    {
        $ids = ['trigger', ...array_column($nodes, 'id')];

        return ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ...$nodes],
            'edges' => array_map(fn (int $i): array => ['from' => $ids[$i], 'to' => $ids[$i + 1]], range(0, count($nodes) - 1))];
    }

    public static function waitStep(int $value = 2, string $unit = 'hours', string $id = 'w'): array
    {
        return ['id' => $id, 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => $value, 'unit' => $unit]]];
    }

    public static function messageStep(string $id = 'wa', string $template = 'wa_cod_confirm', string $kind = 'utility'): array
    {
        return ['id' => $id, 'type' => 'send_whatsapp', 'config' => ['template_key' => $template, 'kind' => $kind] + ($kind === 'utility' ? ['reclassify_reason' => 'Aviso de algo que la persona pidió'] : [])];
    }

    /** Pasa ese tiempo y corre el programador: primero lo que no pasa, después las esperas que se cumplieron. */
    public function later(int $minutes): void
    {
        $this->travel($minutes)->minutes();
        array_map(fn (string $user) => app(InboxPresence::class)->heartbeat($this->ws->id, $user, true), $this->online);
        $this->artisan('igr:flows:watch')->assertSuccessful();
        $this->flowTick();
    }

    /** @return list<FlowRun> del más viejo al más nuevo */
    public function runs(): array
    {
        return $this->inside(fn () => FlowRun::query()->orderBy('started_at')->orderBy('id')->get()->all());
    }

    /** @return list<string> las cosas (chats, leads, pagos…) por las que entraron, en orden */
    public function entered(): array
    {
        return array_map(fn (FlowRun $run): string => (string) ($run->context['watch']['thing'] ?? ''), $this->runs());
    }

    /** @return array<string, FlowRunStep> los pasos de un recorrido por su nodo */
    public function steps(FlowRun $run): array
    {
        return $this->inside(fn () => FlowRunStep::query()->where('run_id', $run->id)->orderBy('id')->get()->keyBy('node_id')->all());
    }

    /** Un chat de WhatsApp de esa persona (Ana si no se dice). Sin más, abierto, contestado y sin nada por hacer. */
    public function chatOf(array $attrs = [], ?string $contactId = null): Conversation
    {
        return $this->inside(fn () => Conversation::query()->create($attrs + [
            'workspace_id' => $this->ws->id, 'contact_id' => $contactId ?? $this->contact->id, 'status' => 'open',
            'channel_account_id' => ChannelAccount::query()->where('channel', 'whatsapp')->orderBy('id')->firstOrFail()->id,
            'last_inbound_at' => now()->subMinute(), 'last_outbound_at' => now(), 'last_message_at' => now(), 'answered_at' => now(),
            'window_expires_at' => now()->addDay(), 'opened_at' => now()->subHour(),
        ]));
    }

    public function chat(Conversation $chat, array $attrs): Conversation
    {
        $this->inside(fn () => Conversation::query()->whereKey($chat->id)->update($attrs));

        return $this->inside(fn () => $chat->refresh());
    }

    /** Alguien del equipo que atiende la bandeja y está conectado. */
    public function seller(string $name, bool $online = true): User
    {
        $user = $this->addMember($this->ws, WorkspaceRole::Agent);
        $user->forceFill(['name' => $name])->save();
        if ($online) {
            $this->online[] = $user->id;
            app(InboxPresence::class)->heartbeat($this->ws->id, $user->id, true);
        }

        return $user;
    }

    /** Un chat en el que nadie del equipo ha contestado desde hace esos minutos. */
    public function waitingChat(int $minutes = 0, array $attrs = [], ?string $contactId = null): Conversation
    {
        $since = now()->subMinutes($minutes);

        return $this->chatOf($attrs + ['awaiting_since' => $since, 'last_inbound_at' => $since, 'answered_at' => null, 'last_outbound_at' => null], $contactId);
    }

    public function team(string $name, User ...$members): InboxTeam
    {
        return $this->inside(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => $name, 'member_ids' => array_map(fn (User $u): string => $u->id, $members)]));
    }

    /** @return list<ConversationEvent> la historia de un chat, de lo más viejo a lo más nuevo */
    public function history(Conversation $chat, string ...$kinds): array
    {
        return $this->inside(fn () => ConversationEvent::query()->where('conversation_id', $chat->id)->when($kinds !== [], fn ($q) => $q->whereIn('kind', $kinds))->orderBy('id')->get()->all());
    }
}
