<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * «Cuando algo no pasa» (0.93.0) entre espacios de trabajo: la automatización de A solo mira los chats y las citas de A, y no puede elegir
 * un canal, un equipo o un servicio de B. Prefijo: «fwt».
 */

/** @return array{chat: Conversation, appointment: Appointment, channel: string, team: string, service: string} */
function fwtBusiness(Workspace $ws): array
{
    return app(CurrentWorkspace::class)->run($ws, function () use ($ws) {
        $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']);
        $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp', 'status' => 'active']);
        $team = InboxTeam::query()->create(['workspace_id' => $ws->id, 'name' => 'Ventas', 'member_ids' => []]);
        $service = BookingService::query()->create(['workspace_id' => $ws->id, 'name' => 'Valoración', 'slug' => 'valoracion', 'duration_min' => 60, 'price' => '80000', 'location' => 'onsite', 'active' => true]);
        $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open',
            'awaiting_since' => now()->subHour(), 'last_inbound_at' => now()->subHour(), 'last_message_at' => now()->subHour()]);
        $start = now()->addHours(20)->startOfMinute();
        $appointment = Appointment::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'service_id' => $service->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addHour(), 'status' => 'booked']);
        Appointment::query()->whereKey($appointment->id)->update(['created_at' => now()->subDays(5)]);

        return ['chat' => $chat, 'appointment' => $appointment, 'channel' => $account->publicId(), 'team' => $team->publicId(), 'service' => $service->publicId()];
    });
}

/** @return array<string, mixed> */
function fwtTrigger(string $moment, int $value, string $unit, array $settings = []): array
{
    return ['type' => 'watch', 'moment' => $moment, 'for' => ['value' => $value, 'unit' => $unit], 'business_hours' => false, 'settings' => $settings];
}

it('la automatización de A solo mete lo que espera en A', function (string $moment, int $value, string $unit, string $thing) {
    $a = $this->workspaceFor($this->userWith2fa());
    $b = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    [$inA, $inB] = [fwtBusiness($a), fwtBusiness($b)];
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w', 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => 9, 'unit' => 'days']]]],
        'edges' => [['from' => 'trigger', 'to' => 'w']]];
    app(CurrentWorkspace::class)->run($a, function () use ($moment, $value, $unit, $graph) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'De A', 'trigger' => fwtTrigger($moment, $value, $unit), 'graph' => $graph])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE, onlyNew: false);
    });

    $this->artisan('igr:flows:watch')->assertSuccessful();

    $run = FlowRun::withoutWorkspaceScope()->sole();
    expect($run->workspace_id)->toBe($a->id)->and($run->context['watch']['thing'])->toBe($inA[$thing]->id)->not->toBe($inB[$thing]->id);
})->with([['chat_unanswered', 30, 'minutes', 'chat'], ['appointment_unconfirmed', 24, 'hours', 'appointment']]);

it('A no elige un canal, un equipo ni un servicio de B, y cuenta solo lo suyo', function () {
    $owner = $this->userWith2fa();
    $a = $this->workspaceFor($owner);
    $b = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    fwtBusiness($a);
    $theirs = fwtBusiness($b);
    $api = "/api/w/{$a->publicId()}/flows";
    $this->actingAs($owner);
    $path = $api.'/'.$this->postJson($api, ['name' => 'De A'])->assertCreated()->json('id');

    $this->patchJson($path, ['trigger' => fwtTrigger('chat_unanswered', 30, 'minutes', ['channels' => [$theirs['channel']], 'teams' => [$theirs['team']]])])
        ->assertUnprocessable()->assertJsonValidationErrors(['trigger.settings.channels', 'trigger.settings.teams']);
    $this->patchJson($path, ['trigger' => fwtTrigger('appointment_unconfirmed', 24, 'hours', ['services' => [$theirs['service']]])])
        ->assertUnprocessable()->assertJsonValidationErrors('trigger.settings.services');
    $this->patchJson($path, ['trigger' => fwtTrigger('chat_unanswered', 30, 'minutes')])->assertOk();
    expect($this->getJson($path.'/entry')->assertOk()->json('watch.already'))->toBe(1);
});
