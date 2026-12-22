<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\WebPushNotifier;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\NotifyAppointmentTeam;
use App\Domain\Notices\Mail\TeamNoticeMail;
use App\Domain\Services\Leads\Actions\AlertSeller;
use App\Domain\Services\Leads\Actions\AssignLead;
use App\Domain\Services\Leads\Assistant\MorningDigest;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadSeller;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Jobs\HandOverMemberWork;
use App\Domain\Workspaces\Support\TeamMembership;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Quien sale del equipo deja de recibir los datos de los clientes (0.75.0): se quita de vendedores, reglas, equipos, agenda y
 * avisos del navegador, sus leads abiertos y chats pasan a otra persona o quedan sin asignar, y cada envío comprueba que siga.
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    Mail::fake();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->fake = FakeMessageDispatcher::install();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->carlos = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->sofia = $this->addMember($this->ws, WorkspaceRole::Agent);
    ($this->in)(function () {
        $ws = ['workspace_id' => $this->ws->id];
        foreach ([[$this->carlos, '+573009998877'], [$this->sofia, '+573005556677']] as [$user, $phone]) {
            LeadSeller::query()->create($ws + ['user_id' => $user->id, 'phone' => $phone, 'active' => true]);
        }
        $lead = $ws + ['contact_id' => $this->contact->id, 'owner_id' => $this->carlos->id, 'stage' => 'new', 'stage_changed_at' => now(), 'origin' => 'form',
            'score' => 70, 'temperature' => 'hot', 'score_reasons' => [], 'last_activity_at' => now()];
        $this->lead = Lead::query()->create($lead);
        $this->won = Lead::query()->create(['stage' => 'won', 'won_at' => now()] + $lead);
        $this->task = LeadTask::query()->create($ws + ['lead_id' => $this->lead->id, 'contact_id' => $this->contact->id, 'owner_id' => $this->carlos->id, 'kind' => 'task', 'title' => 'Llamar', 'due_at' => now(), 'status' => 'open', 'source' => 'manual']);
        $this->team = InboxTeam::query()->create($ws + ['name' => 'Ventas', 'member_ids' => [$this->carlos->id, $this->sofia->id], 'method' => 'round_robin']);
        $this->staff = BookingStaff::query()->create($ws + ['user_id' => $this->carlos->id, 'name' => 'Carlos', 'timezone' => 'America/Bogota', 'active' => true,
            'calendar' => ['access_token' => 'tok', 'refresh_token' => 'ref', 'expires_at' => time() + 3600]]);
        // Escrito a mano solo con su correo, sin elegirlo de la lista del equipo.
        $this->byEmail = BookingStaff::query()->create($ws + ['name' => 'Carlos (tardes)', 'email' => $this->carlos->email, 'timezone' => 'America/Bogota', 'active' => true]);
        PushSubscription::query()->create($ws + ['user_id' => $this->carlos->id, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/a', 'endpoint_hash' => str_repeat('a', 64), 'keys' => ['p256dh' => 'x', 'auth' => 'y']]);
        $account = ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail();
        $this->chat = Conversation::query()->create($ws + ['contact_id' => $this->contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'assignee_id' => $this->carlos->id]);
        $this->ws->forceFill(['settings' => array_replace_recursive((array) $this->ws->settings, ['inbox' => ['rules' => [
            ['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $this->carlos->publicId()]],
            ['when' => ['intent' => 'purchase'], 'to' => ['user' => $this->sofia->publicId()]],
        ]]])])->save();
    });
});

/** Nada de lo del negocio sigue a nombre de Carlos, salvo lo que ya es historia. */
function memberReleased(object $test): void
{
    expect(($test->in)(fn () => LeadSeller::query()->where('user_id', $test->carlos->id)->sole()->active))->toBeFalse()
        ->and($test->lead->fresh()->owner_id)->toBe($test->sofia->id)->and($test->won->fresh()->owner_id)->toBe($test->carlos->id)
        ->and($test->task->fresh()->owner_id)->toBe($test->sofia->id)
        ->and($test->team->fresh()->members())->toBe([$test->sofia->id])
        ->and(array_column(array_column((array) $test->ws->fresh()->setting('inbox.rules'), 'to'), 'user'))->toBe([$test->sofia->publicId()])
        ->and($test->chat->fresh()->assignee_id)->toBeNull()
        ->and($test->staff->fresh()->active)->toBeFalse()->and($test->staff->fresh()->calendar)->toBeNull()
        ->and($test->byEmail->fresh()->active)->toBeFalse()
        ->and(DB::table('push_subscriptions')->where('user_id', $test->carlos->id)->count())->toBe(0);
}

it('lo quita el dueño: sale de todo y sus leads y chats pasan a otra persona', function () {
    $this->actingAs($this->owner)->deleteJson("/api/w/{$this->ws->publicId()}/members/{$this->carlos->publicId()}")->assertOk();
    memberReleased($this);
    // En Ajustes ya no aparece como vendedor y la historia del lead dice a quién pasó.
    $sellers = $this->getJson("/api/w/{$this->ws->publicId()}/leads/settings")->assertOk()->json('sellers');
    expect(array_column(array_column($sellers, 'user'), 'id'))->toBe([$this->sofia->publicId()]);
    expect(json_decode((string) DB::table('lead_activities')->where('lead_id', $this->lead->id)->where('kind', 'owner')->value('data'), true))
        ->toMatchArray(['from' => $this->carlos->publicId(), 'to' => $this->sofia->publicId(), 'to_name' => $this->sofia->name]);
});

it('se va él mismo o lo quita la plataforma: igual', function (string $how) {
    if ($how === 'se va') {
        $this->ws->users()->updateExistingPivot($this->carlos->id, ['role' => WorkspaceRole::Admin->value]);
        $this->carlos->forceFill(['two_factor_secret' => $this->owner->two_factor_secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($this->carlos)->deleteJson("/api/w/{$this->ws->publicId()}/members/{$this->carlos->publicId()}")->assertOk();
    } else {
        $this->actingAs($this->userWith2fa(['is_platform_admin' => true]))
            ->deleteJson('/api/platform/accounts/'.$this->ws->account->publicId().'/members/'.$this->carlos->publicId(), ['workspace_id' => $this->ws->publicId()])->assertSuccessful();
    }
    memberReleased($this);
})->with(['se va', 'plataforma']);

it('sin más vendedores, los leads quedan sin vendedor; si volvió antes de repartir, no se toca nada', function () {
    ($this->in)(fn () => LeadSeller::query()->where('user_id', $this->sofia->id)->update(['active' => false]));
    ($this->in)(fn () => HandOverMemberWork::dispatchSync($this->ws->id, $this->carlos->id));
    expect($this->lead->fresh()->owner_id)->toBe($this->carlos->id)->and($this->chat->fresh()->assignee_id)->toBe($this->carlos->id);

    $this->actingAs($this->owner)->deleteJson("/api/w/{$this->ws->publicId()}/members/{$this->carlos->publicId()}")->assertOk();
    expect($this->lead->fresh()->owner_id)->toBeNull()->and($this->task->fresh()->owner_id)->toBeNull();
});

it('otro negocio donde también está no cambia', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $other->users()->attach($this->carlos->id, ['role' => WorkspaceRole::Agent->value]);
    $seller = app(CurrentWorkspace::class)->run($other, fn () => LeadSeller::query()->create(['workspace_id' => $other->id, 'user_id' => $this->carlos->id, 'phone' => '+573009998877', 'active' => true]));
    $this->actingAs($this->owner)->deleteJson("/api/w/{$this->ws->publicId()}/members/{$this->carlos->publicId()}")->assertOk();
    expect(DB::table('lead_sellers')->where('id', $seller->id)->value('active'))->toBe(1)->and(TeamMembership::has($other->id, $this->carlos->id))->toBeTrue();
});

/*
 * Lo de abajo prueba cada envío solo, como si hubiera salido antes de la 0.75.0: la persona ya no está en el equipo pero todo
 * sigue a su nombre.
 */
it('el aviso de un lead y el resumen de la mañana comprueban que siga en el equipo', function () {
    $this->ws->users()->detach($this->carlos->id);
    $this->travelTo(CarbonImmutable::parse('2026-11-17 07:10:00', 'America/Bogota'));
    ($this->in)(function () {
        LeadSettings::query()->create(['workspace_id' => $this->ws->id, 'assistant' => ['digest' => true]]);
        app(AlertSeller::class)->handle($this->ws, $this->lead->fresh(), LeadSettings::for($this->ws->id), 'hot');
        $this->lead->fresh()->forceFill(['last_activity_at' => now()])->save();
        app(MorningDigest::class)->handle($this->ws);
        expect(app(AssignLead::class)->handle($this->lead->fresh(), LeadSettings::for($this->ws->id)))->toBe($this->sofia->id);
    });
    $to = array_map(fn ($m) => $m->to, $this->fake->dispatched);
    // El lead caliente les llega a los dueños en vez de perderse.
    expect($to)->toContain($this->owner->email)->not->toContain('+573009998877')->not->toContain($this->carlos->email);
});

it('los avisos de un chat, del navegador y de una cita comprueban que siga en el equipo', function () {
    $this->ws->users()->detach($this->carlos->id);
    $push = FakePushNotifier::install();
    ($this->in)(function () {
        app(InboxAlerts::class)->inbound($this->ws, $this->chat->fresh(), $this->carlos->id);
        expect(InboxAlerts::targets($this->ws, $this->carlos->id))->toBe([$this->owner->id])
            ->and(app(WebPushNotifier::class)->notify($this->ws->id, $this->carlos->id, new PushMessage('Hola', '/w')))->toBe(0);
        $service = BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Asesoría', 'slug' => 'asesoria', 'duration_min' => 30]);
        $appointment = Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $service->id, 'staff_id' => $this->staff->id,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addMinutes(30), 'status' => 'confirmed', 'channel' => 'manual']);
        app()->call([new NotifyAppointmentTeam($this->ws->id, $appointment->id, 'booked'), 'handle']);
    });
    expect(array_column($push->sent, 'user'))->not->toContain($this->carlos->id);
    Mail::assertNotSent(TeamNoticeMail::class, fn (TeamNoticeMail $m) => $m->hasTo($this->carlos->email));
    expect(DB::table('notices')->where('user_id', $this->carlos->id)->count())->toBe(0);
});

it('de una lista escrita a mano sale el correo y el WhatsApp de quien se fue, no el de alguien de afuera', function () {
    $this->actingAs($this->owner)->deleteJson("/api/w/{$this->ws->publicId()}/members/{$this->carlos->publicId()}")->assertOk();
    // Otra persona con cuenta en la plataforma que nunca fue de este equipo (el contador).
    $accountant = $this->userWith2fa(['email' => 'contador@ejemplo.com']);
    ($this->in)(fn () => expect(TeamMembership::withoutFormer($this->ws->id, [mb_strtoupper($this->carlos->email), $accountant->email, 'socio@ejemplo.com', $this->sofia->email]))
        ->toBe([$accountant->email, 'socio@ejemplo.com', $this->sofia->email])
        ->and(TeamMembership::withoutFormer($this->ws->id, ['+57 300 999 8877', '+573005556677', '+573110000000']))->toBe(['+573005556677', '+573110000000']));
});
