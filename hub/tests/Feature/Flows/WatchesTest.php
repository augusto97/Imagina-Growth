<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Health\ReviewFlowHealth;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowWatch;
use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Support\FlowFixtures;

require_once __DIR__.'/../Bookings/BookingFixtures.php';

uses(FlowFixtures::class);

/*
 * «Cuando algo no pasa» (0.93.0, docs/diseno/reglas-y-ritmo.md §2): una automatización empieza porque nadie contesta un chat o porque una
 * cita sigue sin confirmar. Lo que se cuida: entra una vez por cada vez que pasa, nunca lo que ya estaba así antes de prenderla, y si
 * entretanto alguien contesta, a esa persona no le llega nada.
 */

beforeEach(function () {
    $this->flowWorld();
    $this->fake = FakeMessageDispatcher::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota')); // miércoles
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

/** Un chat donde el cliente escribió hace `$minutes` y nadie ha contestado. */
function wtcChat($test, int $minutes = 0, array $attrs = [], ?string $contactId = null): Conversation
{
    return ($test->in)(function () use ($test, $minutes, $attrs, $contactId) {
        $at = now()->subMinutes($minutes);

        return Conversation::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $contactId ?? $test->contact->id,
            'channel_account_id' => ChannelAccount::query()->where('channel', 'whatsapp')->sole()->id, 'status' => 'open', 'awaiting_since' => $at, 'last_inbound_at' => $at,
            'last_message_at' => $at, 'window_expires_at' => $at->copy()->addDay()]);
    });
}

function wtcAnswer($test, Conversation $chat): void
{
    ($test->in)(fn () => Conversation::query()->whereKey($chat->id)->update(['awaiting_since' => null, 'last_outbound_at' => now()]));
}

function wtcWrites($test, Conversation $chat): void
{
    ($test->in)(fn () => Conversation::query()->whereKey($chat->id)->update(['status' => 'open', 'awaiting_since' => now(), 'last_inbound_at' => now()]));
}

/** @return array<string, mixed> */
function wtcTrigger(array $patch = []): array
{
    return $patch + ['type' => 'watch', 'moment' => 'chat_unanswered', 'for' => ['value' => 30, 'unit' => 'minutes'], 'business_hours' => false, 'settings' => []];
}

/** @return array<string, mixed> */
function wtcUnconfirmed(array $patch = []): array
{
    return wtcTrigger($patch + ['moment' => 'appointment_unconfirmed', 'for' => ['value' => 24, 'unit' => 'hours']]);
}

/** Una automatización con estos pasos en cadena, prendida. `$onlyNew` null: como cualquiera que no sabe de esto. */
function wtcFlow($test, array $trigger, array $nodes = [], array $attrs = [], ?bool $onlyNew = null): Flow
{
    $nodes = $nodes === [] ? [wtcWait(1, 'minutes')] : $nodes;

    return ($test->in)(function () use ($trigger, $nodes, $attrs, $onlyNew) {
        $flow = app(SaveFlow::class)->handle(null, $attrs + ['name' => 'Nadie contesta', 'trigger' => $trigger, 'graph' => wtcGraph($nodes)])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE, onlyNew: $onlyNew);

        return $flow->refresh();
    });
}

/** @return array<string, mixed> */
function wtcGraph(array $nodes): array
{
    $ids = ['trigger', ...array_column($nodes, 'id')];
    $edges = array_map(fn (int $i): array => ['from' => $ids[$i], 'to' => $ids[$i + 1]], range(0, count($nodes) - 1));

    return ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ...$nodes], 'edges' => $edges];
}

function wtcWait(int $value = 2, string $unit = 'hours', string $id = 'w'): array
{
    return ['id' => $id, 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => $value, 'unit' => $unit]]];
}

function wtcSend(string $id = 'wa'): array
{
    return ['id' => $id, 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_cod_confirm', 'kind' => 'utility', 'reclassify_reason' => 'Aviso de algo que la persona pidió']];
}

/** Pasan `$minutes` y corre el programador: primero lo que no pasa, después las esperas que se cumplieron. */
function wtcLater($test, int $minutes): void
{
    $test->travel($minutes)->minutes();
    $test->artisan('igr:flows:watch')->assertSuccessful();
    $test->artisan('igr:flows:tick')->assertSuccessful();
}

/** @return list<FlowRun> del más viejo al más nuevo */
function wtcRuns($test): array
{
    return ($test->in)(fn () => FlowRun::query()->orderBy('started_at')->orderBy('id')->get()->all());
}

function wtcAppointment($test, string $at, array $attrs = []): Appointment
{
    $test->service ??= bookingService($test->ws);
    $start = CarbonImmutable::parse($at, 'America/Bogota')->utc();

    return ($test->in)(fn () => Appointment::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'service_id' => $test->service->id,
        'starts_at' => $start, 'ends_at' => $start->addHour(), 'status' => 'booked']));
}

it('entra el chat que nadie contesta cuando se cumple su tiempo, una sola vez', function () {
    $flow = wtcFlow($this, wtcTrigger(), [wtcWait(2, 'days')]);
    $chat = wtcChat($this);

    wtcLater($this, 29);
    expect(wtcRuns($this))->toBe([]);
    wtcLater($this, 1);
    $run = wtcRuns($this)[0];
    expect($run->flow_id)->toBe($flow->id)->and($run->contact_id)->toBe($this->contact->id)->and($run->status)->toBe('waiting')
        ->and($run->context['trigger'])->toBe('watch.chat_unanswered')
        ->and($run->context['props']['conversation_id'])->toBe($chat->publicId())
        ->and($run->context['props']['channel'])->toBe('whatsapp')
        ->and($run->trigger_key)->toStartWith('watch:');

    foreach ([1, 30, 600] as $minutes) {
        wtcLater($this, $minutes);
    }
    expect(wtcRuns($this))->toHaveCount(1);
});

it('un chat que la IA atiende sola no espera a nadie; el que ella pasó a una persona, sí, desde que lo pasó', function () {
    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->fresh()->settings, [])])->save();
    $alone = wtcChat($this, 0, ['status' => 'open', 'awaiting_since' => null]);
    wtcFlow($this, wtcTrigger());
    wtcLater($this, 90);
    expect(wtcRuns($this))->toBe([]);

    ($this->in)(fn () => Conversation::query()->whereKey($alone->id)->update(['ai_hold' => 'handoff', 'person_since' => now()]));
    wtcLater($this, 29);
    expect(wtcRuns($this))->toBe([]);
    // La IA le sigue haciendo compañía: el mensaje nuevo no vuelve a empezar la cuenta.
    ($this->in)(fn () => Conversation::query()->whereKey($alone->id)->update(['awaiting_since' => null, 'last_inbound_at' => now()]));
    wtcLater($this, 1);
    expect(wtcRuns($this))->toHaveCount(1);
});

it('si contestan antes de tiempo no entra; si después el cliente vuelve a escribir y nadie contesta, es otra vez', function () {
    wtcFlow($this, wtcTrigger());
    $chat = wtcChat($this);
    wtcLater($this, 20);
    wtcAnswer($this, $chat);
    wtcLater($this, 60);
    expect(wtcRuns($this))->toBe([]);

    wtcWrites($this, $chat);
    wtcLater($this, 30);
    expect(wtcRuns($this))->toHaveCount(1);
    wtcAnswer($this, $chat);
    $this->travel(5)->minutes();
    wtcWrites($this, $chat);
    wtcLater($this, 30);
    expect(wtcRuns($this))->toHaveCount(2);
});

it('lo que ya estaba así cuando la prendieron no entra; lo que iba contando, sí', function () {
    $old = wtcChat($this, 45);
    $other = $this->flowContact('leo@ejemplo.com', '+573009998877');
    $counting = wtcChat($this, 20, contactId: $other->id);
    wtcFlow($this, wtcTrigger());

    foreach ([0, 5, 5, 60] as $minutes) {
        wtcLater($this, $minutes);
    }
    $runs = wtcRuns($this);
    expect($runs)->toHaveCount(1)->and($runs[0]->context['watch']['thing'])->toBe($counting->id);

    // El viejo vuelve a escribir después de que le contestan: esa espera sí es nueva.
    wtcAnswer($this, $old);
    $this->travel(1)->minutes();
    wtcWrites($this, $old);
    wtcLater($this, 30);
    expect(array_map(fn ($r) => $r->context['watch']['thing'], wtcRuns($this)))->toBe([$counting->id, $old->id]);
});

it('la persona puede pedir que también entren los que ya estaban así, y solo esa vez', function () {
    wtcChat($this, 45);
    $flow = wtcFlow($this, wtcTrigger(), onlyNew: false);
    wtcLater($this, 0);
    expect(wtcRuns($this))->toHaveCount(1);

    // Desde ahí, solo lo que cumpla su tiempo: pausada mientras uno cumple el suyo, ese ya no entra.
    $late = wtcChat($this, 10, contactId: $this->flowContact('leo@ejemplo.com', '+573009998877')->id);
    ($this->in)(fn () => app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::PAUSED));
    expect(FlowWatch::withoutWorkspaceScope()->count())->toBe(0);
    wtcLater($this, 40);
    ($this->in)(fn () => app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE));
    wtcLater($this, 40);
    expect(array_filter(wtcRuns($this), fn ($r) => $r->context['watch']['thing'] === $late->id))->toBe([]);
});

it('contestan a mitad del recorrido: termina y no sale el mensaje', function () {
    wtcFlow($this, wtcTrigger(), [wtcWait(), wtcSend()]);
    $chat = wtcChat($this);
    wtcLater($this, 30);
    expect(wtcRuns($this)[0]->status)->toBe('waiting');
    wtcAnswer($this, $chat);

    wtcLater($this, 121);
    $run = wtcRuns($this)[0];
    expect($run->status)->toBe('exited')->and($run->exit_reason)->toBe('not_needed')->and($this->fake->dispatched)->toBe([]);
});

it('nadie contesta y pasa la espera: sale el mensaje', function () {
    wtcFlow($this, wtcTrigger(), [wtcWait(), wtcSend()]);
    wtcChat($this);
    wtcLater($this, 30);
    wtcLater($this, 121);
    expect($this->fake->dispatched)->toHaveCount(1)->and(wtcRuns($this)[0]->status)->toBe('completed');
});

it('contestan mientras entraba: termina sin hacer nada y esa vez no cuenta para «una sola vez»', function () {
    $flow = wtcFlow($this, wtcTrigger(), [wtcSend()], ['reentry_policy' => ['mode' => 'once']]);
    $chat = wtcChat($this);
    $this->travel(30)->minutes();
    // Justo entre que se crea el recorrido y que empieza, alguien contesta.
    FlowRun::created(function () use ($chat) {
        DB::table('conversations')->where('id', $chat->id)->update(['awaiting_since' => null]);
        FlowRun::flushEventListeners();
        FlowRun::clearBootedModels();
    });
    wtcLater($this, 0);
    expect(wtcRuns($this))->toHaveCount(1)->and(wtcRuns($this)[0]->exit_reason)->toBe('not_needed')->and($this->fake->dispatched)->toBe([]);

    $this->travel(5)->minutes();
    wtcWrites($this, $chat);
    wtcLater($this, 30);
    expect(wtcRuns($this))->toHaveCount(2)->and($this->fake->dispatched)->toHaveCount(1)->and($flow->reentry_policy['mode'])->toBe('once');
});

it('lo que hace la propia automatización no la corta: asigna, cierra la espera y sigue', function () {
    wtcFlow($this, wtcTrigger(), [['id' => 'tag', 'type' => 'tag', 'config' => ['add' => ['sin respuesta']]], wtcWait(1), wtcSend()]);
    $chat = wtcChat($this);
    // Mientras corre el paso, el chat deja de esperar por algo de este recorrido.
    Contact::updated(function () use ($chat) {
        DB::table('conversations')->where('id', $chat->id)->update(['awaiting_since' => null]);
    });
    wtcLater($this, 30);
    Contact::flushEventListeners();
    Contact::clearBootedModels();
    expect(wtcRuns($this)[0]->context['watch']['settled'] ?? false)->toBeTrue();
    wtcLater($this, 61);
    expect($this->fake->dispatched)->toHaveCount(1)->and(wtcRuns($this)[0]->status)->toBe('completed');
});

it('una espera nueva termina el recorrido de la anterior y empieza el suyo', function () {
    wtcFlow($this, wtcTrigger(), [wtcWait(1, 'days'), wtcSend()]);
    $chat = wtcChat($this);
    wtcLater($this, 30);
    wtcAnswer($this, $chat);
    $this->travel(5)->minutes();
    wtcWrites($this, $chat);
    wtcLater($this, 30);

    expect(array_map(fn ($r) => [$r->status, $r->exit_reason], wtcRuns($this)))->toBe([['exited', 'not_needed'], ['waiting', null]])
        ->and($this->fake->dispatched)->toBe([]);
});

it('con «una vez» o «cada N días», una espera nueva no toca el recorrido que ya va', function (array $policy) {
    wtcFlow($this, wtcTrigger(), [wtcWait(1, 'days')], ['reentry_policy' => $policy]);
    $chat = wtcChat($this);
    wtcLater($this, 30);
    wtcAnswer($this, $chat);
    $this->travel(5)->minutes();
    wtcWrites($this, $chat);
    wtcLater($this, 30);
    expect(array_map(fn ($r) => $r->status, wtcRuns($this)))->toBe(['waiting']);
})->with([[['mode' => 'once']], [['mode' => 'every_days', 'days' => 7]]]);

it('dos chats de la misma persona son dos esperas, y cada recorrido actúa en el suyo', function () {
    $instagram = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => '@tienda', 'status' => 'active']));
    $lola = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    wtcFlow($this, wtcTrigger(), [['id' => 'a', 'type' => 'assign_agent', 'config' => ['mode' => 'user', 'user_id' => $lola->publicId()]]]);
    $first = wtcChat($this);
    $this->travel(10)->minutes();
    $second = wtcChat($this, 0, ['channel_account_id' => $instagram->id]);

    wtcLater($this, 20);
    $owner = fn (Conversation $c) => ($this->in)(fn () => Conversation::query()->find($c->id)->assignee_id);
    expect(wtcRuns($this))->toHaveCount(1)->and($owner($first))->toBe($lola->id)->and($owner($second))->toBeNull();
    wtcLater($this, 10);
    expect(wtcRuns($this))->toHaveCount(2)->and($owner($second))->toBe($lola->id);
});

it('solo los canales y los equipos elegidos', function () {
    $team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->owner->id]]));
    $instagram = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => '@tienda', 'status' => 'active']));
    wtcFlow($this, wtcTrigger(['settings' => ['channels' => [$instagram->publicId()], 'teams' => [$team->publicId()]]]));
    wtcChat($this, 0, ['team_id' => $team->id]);
    $right = wtcChat($this, 0, ['channel_account_id' => $instagram->id, 'team_id' => $team->id], $this->flowContact('leo@ejemplo.com', '+573009998877')->id);
    wtcChat($this, 0, ['channel_account_id' => $instagram->id], $this->flowContact('sol@ejemplo.com', '+573008887766')->id);

    wtcLater($this, 30);
    expect(array_map(fn ($r) => $r->context['watch']['thing'], wtcRuns($this)))->toBe([$right->id]);
});

it('contando solo el horario del negocio, la noche no corre', function () {
    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->fresh()->settings, ['business_hours' => array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat'], '08:00-18:00')])])->save();
    wtcFlow($this, wtcTrigger(['for' => ['value' => 60, 'unit' => 'minutes'], 'business_hours' => true]));
    $this->travelTo(CarbonImmutable::parse('2026-11-18 17:30:00', 'America/Bogota'));
    wtcChat($this);

    wtcLater($this, 60); // 18:30: solo han corrido 30 abiertos
    wtcLater($this, 13 * 60); // 7:30 del día siguiente
    wtcLater($this, 59); // 8:29
    expect(wtcRuns($this))->toBe([]);
    wtcLater($this, 1); // 8:30
    expect(wtcRuns($this))->toHaveCount(1);
});

it('cambiar un mensaje no vuelve a contar; cambiar el tiempo, sí, desde ese momento', function () {
    $flow = wtcFlow($this, wtcTrigger(), [wtcWait(2, 'days')]);
    $before = FlowWatch::withoutWorkspaceScope()->sole()->counts_from;
    wtcChat($this);
    $this->travel(20)->minutes();
    ($this->in)(function () use ($flow) {
        app(SaveFlow::class)->handle($flow->refresh(), ['name' => 'Otro nombre', 'graph' => wtcGraph([wtcWait(3, 'days')])]);
        app(PublishFlow::class)->handle($flow->refresh());
    });
    expect(FlowWatch::withoutWorkspaceScope()->sole()->counts_from->equalTo($before))->toBeTrue();

    // Ahora son 15 minutos: el chat que ya lleva 20 no entra de golpe.
    ($this->in)(function () use ($flow) {
        app(SaveFlow::class)->handle($flow->refresh(), ['trigger' => wtcTrigger(['for' => ['value' => 15, 'unit' => 'minutes']])]);
        app(PublishFlow::class)->handle($flow->refresh());
    });
    foreach ([0, 10, 30] as $minutes) {
        wtcLater($this, $minutes);
    }
    expect(wtcRuns($this))->toBe([]);
    wtcChat($this, 0, contactId: $this->flowContact('leo@ejemplo.com', '+573009998877')->id);
    wtcLater($this, 15);
    expect(wtcRuns($this))->toHaveCount(1);
});

it('si el programador estuvo caído, entra lo que se cumplió entretanto, pero no lo de hace más de un mes', function () {
    wtcFlow($this, wtcTrigger(['for' => ['value' => 2, 'unit' => 'days']]));
    $recent = wtcChat($this, 0, contactId: $this->flowContact('leo@ejemplo.com', '+573009998877')->id);
    $this->travel(20)->days();
    wtcLater($this, 0);
    expect(array_map(fn ($r) => $r->context['watch']['thing'], wtcRuns($this)))->toBe([$recent->id]);

    $forgotten = wtcChat($this);
    $this->travel(33)->days();
    wtcLater($this, 0);
    expect(array_map(fn ($r) => $r->context['watch']['thing'], wtcRuns($this)))->not->toContain($forgotten->id);
});

it('una cita sin confirmar entra cuando faltan 24 horas; una confirmada, no', function () {
    wtcFlow($this, wtcUnconfirmed(), [wtcWait(), wtcSend()]);
    $pending = wtcAppointment($this, '2026-11-20 15:00');
    wtcAppointment($this, '2026-11-20 16:00', ['status' => 'confirmed']);

    // Con un tiempo largo se mira cada cuarto de hora, como mucho.
    $this->travelTo(CarbonImmutable::parse('2026-11-19 14:59:00', 'America/Bogota'));
    wtcLater($this, 0);
    expect(wtcRuns($this))->toBe([]);
    wtcLater($this, 15);
    $runs = wtcRuns($this);
    expect($runs)->toHaveCount(1)->and($runs[0]->context['props']['appointment_id'])->toBe($pending->publicId())
        ->and($runs[0]->context['props']['service_name'])->toBe('Valoración inicial')
        ->and($runs[0]->context['trigger'])->toBe('watch.appointment_unconfirmed');

    // La confirma mientras tanto: no le llega «¿vienes mañana?».
    ($this->in)(fn () => Appointment::query()->whereKey($pending->id)->update(['status' => 'confirmed']));
    wtcLater($this, 121);
    expect(wtcRuns($this)[0]->exit_reason)->toBe('not_needed')->and($this->fake->dispatched)->toBe([]);
});

it('a quien agendó hoy para mañana temprano no se le pide que confirme', function () {
    wtcFlow($this, wtcUnconfirmed());
    wtcAppointment($this, '2026-11-19 09:00');
    foreach ([0, 30, 600] as $minutes) {
        wtcLater($this, $minutes);
    }
    expect(wtcRuns($this))->toBe([]);
});

it('si cambian la hora de la cita, la espera es la de la hora nueva', function () {
    wtcFlow($this, wtcUnconfirmed(), [wtcWait(20), wtcSend()]);
    $appointment = wtcAppointment($this, '2026-11-20 15:00');
    $this->travelTo(CarbonImmutable::parse('2026-11-19 15:00:00', 'America/Bogota'));
    wtcLater($this, 0);
    expect(wtcRuns($this))->toHaveCount(1);

    $new = CarbonImmutable::parse('2026-11-24 10:00', 'America/Bogota')->utc();
    ($this->in)(fn () => Appointment::query()->whereKey($appointment->id)->update(['starts_at' => $new, 'ends_at' => $new->addHour(), 'status' => 'rescheduled',
        'reminders' => json_encode(['rescheduled' => now()->toIso8601String()])]));
    wtcLater($this, 20 * 60);
    expect(wtcRuns($this)[0]->exit_reason)->toBe('not_needed')->and($this->fake->dispatched)->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00', 'America/Bogota'));
    wtcLater($this, 0);
    expect(wtcRuns($this))->toHaveCount(2)->and(wtcRuns($this)[1]->status)->toBe('waiting');

    // La movió ya faltando menos de un día para la nueva: acaba de decirlo.
    $soon = CarbonImmutable::parse('2026-11-23 20:00', 'America/Bogota')->utc();
    ($this->in)(fn () => Appointment::query()->whereKey($appointment->id)->update(['starts_at' => $soon, 'ends_at' => $soon->addHour(), 'reminders' => json_encode(['rescheduled' => now()->toIso8601String()])]));
    wtcLater($this, 30);
    expect(wtcRuns($this))->toHaveCount(2);
});

it('una automatización con un error no detiene a las demás, y lo suyo se vuelve a intentar', function () {
    $bad = new class implements WatchedMoment
    {
        public int $asked = 0;

        public function key(): string
        {
            return 'prueba_falla';
        }

        public function subject(): string
        {
            return 'chat';
        }

        public function direction(): string
        {
            return self::AFTER;
        }

        public function span(): array
        {
            return ['units' => ['minutes'], 'min' => 300, 'max' => 86400, 'value' => 30, 'unit' => 'minutes'];
        }

        public function businessHours(): bool
        {
            return false;
        }

        public function available(Workspace $workspace): bool
        {
            return true;
        }

        public function settings(Workspace $workspace, array $raw, array &$errors): array
        {
            return [];
        }

        public function choices(Workspace $workspace): array
        {
            return [];
        }

        public function data(): array
        {
            return [];
        }

        public function like(): ?string
        {
            return null;
        }

        public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
        {
            $this->asked++;

            throw new RuntimeException('se cayó');
        }

        public function props(Workspace $workspace, array $ids): array
        {
            return [];
        }

        public function words(string $time): string
        {
            return '';
        }

        public function alongside(Workspace $workspace): array
        {
            return [];
        }

        public function why(string $time): string
        {
            return '';
        }

        public function ended(Workspace $workspace, string $thing, CarbonImmutable $since): ?array
        {
            return null;
        }
    };
    app()->instance('wtc.bad', $bad);
    app()->tag(['wtc.bad'], WatchedMoment::TAG);
    app()->forgetInstance(WatchedMoments::class);
    wtcFlow($this, ['type' => 'watch', 'moment' => 'prueba_falla', 'for' => ['value' => 30, 'unit' => 'minutes']]);
    wtcFlow($this, wtcTrigger());
    wtcChat($this);

    wtcLater($this, 30);
    expect(wtcRuns($this))->toHaveCount(1)->and($bad->asked)->toBe(1)
        ->and(FlowWatch::withoutWorkspaceScope()->where('moment', 'prueba_falla')->sole()->next_at->isFuture())->toBeTrue();
    wtcLater($this, 6);
    expect($bad->asked)->toBe(2);
});

it('si uno no puede entrar, los demás entran y ese se intenta cinco veces', function () {
    wtcFlow($this, wtcTrigger());
    $stuck = wtcChat($this);
    $fine = wtcChat($this, 0, contactId: $this->flowContact('leo@ejemplo.com', '+573009998877')->id);
    $tries = 0;
    FlowRun::creating(function (FlowRun $run) use (&$tries, $stuck) {
        if ($run->contact_id === $stuck->contact_id) {
            $tries++;

            throw new RuntimeException('no se pudo');
        }
    });
    try {
        foreach ([30, 1, 1, 1, 1, 1, 60] as $minutes) {
            wtcLater($this, $minutes);
        }
    } finally {
        FlowRun::flushEventListeners();
        FlowRun::clearBootedModels();
    }
    expect($tries)->toBe(5)->and(array_map(fn ($r) => $r->context['watch']['thing'], wtcRuns($this)))->toBe([$fine->id]);
});

it('archivada no se revisa y, borrada, no deja nada', function () {
    $flow = wtcFlow($this, wtcTrigger(), [wtcWait()]);
    wtcChat($this);
    wtcLater($this, 30);
    expect(DB::table('flow_watch_hits')->count())->toBe(1);
    $this->actingAs($this->owner)->deleteJson($this->api('/'.$flow->publicId()))->assertSuccessful(); // ya corrió: se archiva
    expect(FlowWatch::withoutWorkspaceScope()->count())->toBe(0)->and(DB::table('flow_watch_hits')->count())->toBe(1);
    ($this->in)(fn () => Flow::query()->findOrFail($flow->id)->delete());
    expect(DB::table('flow_watch_hits')->count())->toBe(0);
});

it('un negocio cerrado no se revisa', function () {
    wtcFlow($this, wtcTrigger());
    wtcChat($this);
    $this->ws->forceFill(['closed_at' => now()])->save();
    wtcLater($this, 40);
    expect(DB::table('flow_runs')->count())->toBe(0);
});

it('la pantalla sabe qué se puede esperar, cuántos ya están así y qué está mal escrito', function () {
    wtcChat($this, 45);
    $this->actingAs($this->owner);
    $watches = $this->getJson($this->api('/options'))->assertOk()->json('watches');
    expect(array_column($watches, 'available', 'key'))->toMatchArray(['chat_unanswered' => true, 'appointment_unconfirmed' => false])
        ->and($watches[array_search('chat_unanswered', array_column($watches, 'key'), true)]['default'])->toBe(['value' => 30, 'unit' => 'minutes']);

    $path = '/'.$this->postJson($this->api(), ['name' => 'Nadie contesta'])->assertCreated()->json('id');
    $flow = $this->patchJson($this->api($path), ['trigger' => wtcTrigger(), 'reentry_policy' => ['mode' => 'always'], 'graph' => wtcGraph([wtcWait()])])->assertOk()->json();
    expect($flow['trigger'])->toBe(['type' => 'watch', 'moment' => 'chat_unanswered', 'for' => ['value' => 30, 'unit' => 'minutes'], 'business_hours' => false, 'settings' => ['channels' => [], 'teams' => []]])
        ->and($flow['issues'])->toBe([]);
    expect($this->getJson($this->api($path.'/entry'))->assertOk()->json('watch'))->toBe(['already' => 1]);

    $this->patchJson($this->api($path), ['trigger' => wtcTrigger(['for' => ['value' => 1, 'unit' => 'minutes'], 'settings' => ['channels' => ['cha_01JZZZZZZZZZZZZZZZZZZZZZZZ']]])])
        ->assertUnprocessable()->assertJsonValidationErrors(['trigger.for' => 'Pon un tiempo entre 5 minutos y 30 días.', 'trigger.settings.channels']);
    $this->patchJson($this->api($path), ['trigger' => ['type' => 'watch', 'moment' => 'otra_cosa']])->assertUnprocessable()->assertJsonValidationErrors('trigger.moment');
});

it('se puede probar sin que nadie esté esperando, y dice qué espera cuando no ha entrado nadie', function () {
    $flow = wtcFlow($this, wtcTrigger(), [wtcWait(), wtcSend()]);
    ($this->in)(fn () => app(ReviewFlowHealth::class)->handle($this->ws));
    $said = fn (): ?string => $this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('data.0.health.message');
    expect($said())->toBe('Espera a que nadie de tu equipo conteste un chat en 30 minutos.');

    // La prueba no depende de un chat de verdad: recorre todos sus pasos y le llega a quien prueba.
    $test = $this->postJson($this->api("/{$flow->publicId()}/test"), ['phone' => '+573001112233'])->assertOk()->json();
    expect(array_column($test['steps'], 'outcome'))->toContain('sent')
        ->and(($this->in)(fn () => FlowRun::findByPublicId($test['run_id'])->context['trigger']))->toBe('watch.chat_unanswered');
});
