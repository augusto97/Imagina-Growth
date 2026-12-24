<?php

use App\Domain\Approvals\Jobs\SettleApprovals;
use App\Domain\Approvals\Jobs\TellRequester;
use App\Domain\Approvals\Mail\ApprovalMail;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Campaigns\Models\Campaign;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Approvals\ApprovalFixtures;

/* El tiempo de una aprobación (0.94.0, docs/diseno/para-la-agencia.md §3): un recordatorio el día antes, y sin respuesta no sale. */

uses(ApprovalFixtures::class);

beforeEach(function () {
    $this->approvalWorld();
    Mail::fake();
    Queue::fake([TellRequester::class]);
});

it('el día antes se recuerda una sola vez, a quien aprueba y a quien la pidió', function () {
    $campaign = $this->apqCampaign();
    $this->apqAsk([$campaign]);
    Mail::assertQueued(ApprovalMail::class, 1);

    $this->travelTo('2026-11-25 14:59:00');
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    Mail::assertQueued(ApprovalMail::class, 1);

    $this->travelTo('2026-11-25 15:00:00');
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    Mail::assertQueued(ApprovalMail::class, 2);
    Mail::assertQueued(ApprovalMail::class, fn (ApprovalMail $m) => $m->again && $m->title === 'Falta tu respuesta: una campaña de Café La Montaña');
    Queue::assertPushed(TellRequester::class, 1);
    Queue::assertPushed(TellRequester::class, fn (TellRequester $j) => $j->notice['kind'] === 'campaign.approval_reminder' && $j->notice['title'] === 'Laura todavía no aprueba «Rebajas»');
});

it('las que vencen casi juntas van en un solo recordatorio, y la del mes siguiente tiene el suyo', function () {
    $this->apqAsk([
        $this->apqCampaign('Una', ['send_at' => '2026-11-26T15:00:00Z']), $this->apqCampaign('Dos', ['send_at' => '2026-11-27T15:00:00Z']), $this->apqCampaign('Tres', ['send_at' => '2026-12-20T15:00:00Z']),
    ]);
    $this->travelTo('2026-11-25 15:00:00');
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    Mail::assertQueued(ApprovalMail::class, fn (ApprovalMail $m) => $m->again && count($m->campaigns) === 2);
    $this->travelTo('2026-11-26 15:00:00');
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    Mail::assertQueued(ApprovalMail::class, 2);
    $this->travelTo('2026-12-19 15:00:00');
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    Mail::assertQueued(ApprovalMail::class, 3);
});

it('pedida con menos de un día no hay recordatorio', function () {
    $this->apqAsk([$this->apqCampaign(patch: ['send_at' => '2026-11-24T13:00:00Z'])]);
    expect(DB::table('approval_items')->value('remind_at'))->toBeNull();
});

it('si llega la hora sin respuesta no sale, y se le dice a quien la pidió con «Pídela para otra fecha»', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $this->travelTo('2026-11-26 14:58:00');
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    $this->artisan('igr:campaigns:tick')->assertSuccessful();
    $this->artisan('igr:approvals:tick')->assertSuccessful();

    expect($campaign->refresh()->status)->toBe(Campaign::DRAFT)
        ->and($this->apqState($campaign)->status)->toBe(ApprovalItem::EXPIRED)
        ->and(DB::table('audit_logs')->where('action', 'campaign.approval_expired')->count())->toBe(1);
    Queue::assertPushed(TellRequester::class, 1);
    Queue::assertPushed(TellRequester::class, fn (TellRequester $j) => $j->notice['kind'] === 'campaign.approval_expired' && $j->notice['title'] === 'No salió «Rebajas»: Laura no alcanzó a aprobarla'
        && $j->notice['body'] === 'Pídela para otra fecha.' && str_ends_with((string) $j->notice['path'], '/editar?paso=schedule'));
    expect($request->refresh()->items[0]->live)->toBeTrue();
});

it('sin fecha de envío el enlace sirve 30 días', function () {
    $campaign = $this->apqCampaign(patch: ['send_mode' => 'now', 'send_at' => null]);
    $request = $this->apqAsk([$campaign]);
    expect($request->expires_at->toIso8601ZuluString())->toBe('2026-12-23T15:00:00Z');
    $this->travelTo('2026-12-23 15:01:00');
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    expect($this->apqState($campaign)->status)->toBe(ApprovalItem::EXPIRED);
    Queue::assertPushed(TellRequester::class, fn (TellRequester $j) => $j->notice['title'] === 'Se venció el enlace de «Rebajas»: Laura no respondió');
});

it('retoma la que quedó aprobada sin programar', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $this->inWs(fn () => $request->items[0]->forceFill(['status' => 'approved', 'answered_at' => now(), 'answered_name' => 'Laura'])->save());
    $this->travel(3)->minutes();
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    expect($campaign->refresh()->status)->toBe(Campaign::DRAFT);
    $this->travel(3)->minutes();
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    expect($campaign->refresh()->status)->toBe(Campaign::SCHEDULED);
});

it('si al programarla ya no es lo que aprobó, el aviso pide otra aprobación y no dice lo contrario', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $this->inWs(fn () => $request->items[0]->forceFill(['status' => 'approved', 'answered_at' => now(), 'answered_name' => 'Laura'])->save());
    DB::table('templates')->where('campaign_id', $campaign->id)->update(['subject' => 'Cambiado por fuera']);
    $this->travel(6)->minutes();
    $this->artisan('igr:approvals:tick')->assertSuccessful();

    expect($campaign->refresh()->status)->toBe(Campaign::DRAFT)->and($this->apqState($campaign)->status)->toBe(ApprovalItem::OUTDATED);
    Queue::assertPushed(TellRequester::class, fn (TellRequester $j) => $j->notice['kind'] === 'campaign.approval_outdated'
        && $j->notice['body'] === 'Después de que Laura la aprobó cambió el asunto. Pídela otra vez.');
    Queue::assertNotPushed(TellRequester::class, fn (TellRequester $j) => str_contains((string) $j->notice['body'], 'no hace falta pedirla otra vez'));
});

it('si el trabajo se cae todas las veces, quien la pidió se entera', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $this->inWs(fn () => $request->items[0]->forceFill(['status' => 'approved', 'answered_at' => now(), 'answered_name' => 'Laura'])->save());
    (new SettleApprovals($this->ws->id, [$request->items[0]->id]))->failed(new RuntimeException('caída'));
    expect($this->apqState($campaign)->outcome)->toBe(ApprovalItem::HELD);
    Queue::assertPushed(TellRequester::class, fn (TellRequester $j) => str_contains((string) $j->notice['body'], 'No pudimos programarla.'));
});
