<?php

use App\Domain\Campaigns\Jobs\ReleaseAwaitingCampaignsJob;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Campaigns\CampaignFixtures;

uses(CampaignFixtures::class);

beforeEach(function () {
    $this->campaignWorkspace();
});

/** Una campaña de WhatsApp con una plantilla que Meta está revisando; devuelve [campaña, ID interno de wa_templates]. */
function pendingCampaign(object $test, array $patch = []): array
{
    $segment = $test->segmentOf('VIP', [$test->contact('Ana'), $test->contact('Luis')]);
    $campaign = $test->readyCampaign([$segment], $patch);
    $tpl = $test->template('whatsapp', 'Promo de diciembre', null, 'PENDING');
    $test->actingAs($test->owner)->patchJson($test->api('/'.$campaign->publicId()), ['template_id' => $tpl])->assertOk();
    $waId = (string) DB::table('templates')->where('id', substr($tpl, 4))->value('wa_template_id');

    return [$campaign->refresh(), $waId];
}

function setMetaStatus(object $test, string $waId, string $status, ?string $reason = null): void
{
    $test->inWs(fn () => WaTemplate::query()->findOrFail($waId)->forceFill(['status' => $status, 'rejected_reason' => $reason])->save());
}

it('«Programar cuando Meta la apruebe» deja la campaña esperando y se programa sola al aprobarse (M5)', function () {
    Queue::fake([DeliverTeamNotice::class]);
    [$campaign, $waId] = pendingCampaign($this, ['send_mode' => 'scheduled', 'send_at' => now()->addDays(2)->toIso8601String()]);
    $id = $campaign->publicId();

    $res = $this->actingAs($this->owner)->postJson($this->api("/$id/wait-for-meta"))->assertOk();
    expect($res->json('status'))->toBe('awaiting_meta')
        ->and($res->json('meta_wait.by'))->toBe($this->owner->id)
        ->and($res->json('editable'))->toBeTrue();
    expect(DB::table('audit_logs')->where('action', 'campaign.awaiting_meta')->where('subject_id', $campaign->id)->exists())->toBeTrue();

    // Mientras Meta revisa, el minutero no la toca.
    $this->artisan('igr:campaigns:tick')->assertSuccessful();
    expect($campaign->refresh()->status)->toBe(Campaign::AWAITING_META);

    // Meta la aprueba (webhook o sincronización): la cola la programa sola, con la revisión recién hecha.
    setMetaStatus($this, $waId, 'APPROVED');
    $campaign->refresh();
    expect($campaign->status)->toBe(Campaign::SCHEDULED)
        ->and($campaign->meta_wait)->toBeNull()
        ->and($campaign->compliance_check['will_send'] ?? null)->toBe(2);
    expect(DB::table('audit_logs')->where('action', 'campaign.approved')->where('subject_id', $campaign->id)->value('changes'))->toContain('after_meta_approval');
    Queue::assertPushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['kind'] === 'campaign.meta_approved' && $j->notice['userIds'] === [$this->owner->id]);
});

it('si Meta la rechaza, la campaña vuelve a borrador con el motivo en palabras, el consejo y un aviso (M5)', function () {
    Queue::fake([DeliverTeamNotice::class]);
    [$campaign, $waId] = pendingCampaign($this);
    $id = $campaign->publicId();
    $this->actingAs($this->owner)->postJson($this->api("/$id/wait-for-meta"))->assertOk()->assertJsonPath('status', 'awaiting_meta');

    setMetaStatus($this, $waId, 'REJECTED', 'INCORRECT_CATEGORY');
    $campaign->refresh();
    expect($campaign->status)->toBe(Campaign::DRAFT)
        ->and($campaign->meta_wait['code'])->toBe('rejected')
        ->and($campaign->meta_wait['reason'])->toBe('INCORRECT_CATEGORY')
        ->and($campaign->meta_wait['message'])->toContain('la categoría no corresponde al contenido')
        ->and($campaign->meta_wait['advice'])->toContain('Marketing');
    Queue::assertPushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['kind'] === 'campaign.meta_rejected'
        && str_contains((string) $j->notice['path'], '/editar?paso=content'));
    // La campaña se ve con el motivo hasta que se cambia el contenido.
    $this->actingAs($this->owner)->getJson($this->api("/$id"))->assertOk()->assertJsonPath('meta_wait.reason', 'INCORRECT_CATEGORY');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['template_id' => $this->template('whatsapp', 'Corregida')])->assertOk()->assertJsonPath('meta_wait', null);
});

it('el minutero programa la que espera aunque el aviso de Meta no haya llegado, y con la fecha vencida sale ya', function () {
    [$campaign, $waId] = pendingCampaign($this, ['send_mode' => 'scheduled', 'send_at' => now()->addHour()->toIso8601String()]);
    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/wait-for-meta'))->assertOk();
    // Meta tardó más que la fecha elegida y su aviso se perdió: el estado cambió sin pasar por el modelo.
    DB::table('wa_templates')->where('id', $waId)->update(['status' => 'APPROVED']);
    DB::table('campaigns')->where('id', $campaign->id)->update(['send_at' => now()->subMinutes(5)]);

    $this->artisan('igr:campaigns:tick')->assertSuccessful();
    $campaign->refresh();
    // Dentro del horario legal la cola de pruebas la envía entera de una vez (`sent`); fuera, los mensajes se aplazan.
    expect($campaign->status)->toBeIn([Campaign::SCHEDULED, Campaign::SENDING, Campaign::SENT])
        ->and($campaign->send_mode)->toBe('now');
});

it('no deja esperar una plantilla que no se ha enviado a Meta, ni campañas que no son de WhatsApp; aprobada, programa de una vez', function () {
    $segment = $this->segmentOf('VIP', [$this->contact('Ana')]);
    $campaign = $this->readyCampaign([$segment]);
    $id = $campaign->publicId();

    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['template_id' => $this->template('whatsapp', 'Suelta', null, null)])->assertOk();
    $res = $this->actingAs($this->owner)->postJson($this->api("/$id/wait-for-meta"))->assertUnprocessable();
    expect($res->json('errors.template_id.0'))->toContain('Primero envía a Meta la plantilla «Black Friday VIP»');

    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['template_id' => $this->template('whatsapp', 'Rechazada', null, 'REJECTED', 'PROMOTIONAL')])->assertOk();
    $this->actingAs($this->owner)->postJson($this->api("/$id/wait-for-meta"))->assertUnprocessable()->assertJsonValidationErrors('template_id');

    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['template_id' => $this->template('whatsapp', 'Aprobada')])->assertOk();
    // Sale de una vez: `sending`, o `sent` si la cola de pruebas ya la envió entera (dentro del horario legal).
    $sent = $this->actingAs($this->owner)->postJson($this->api("/$id/wait-for-meta"))->assertOk();
    expect($sent->json('status'))->toBeIn([Campaign::SENDING, Campaign::SENT]);

    // El asistente sabe cuáles están aprobadas por Meta para elegir solo esas o escribir una nueva.
    $states = collect($this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->json('templates'))->pluck('wa_status', 'name');
    expect($states['Aprobada'])->toBe('APPROVED')->and($states['Rechazada'])->toBe('REJECTED')->and($states['Suelta'])->toBeNull();

    $email = $this->readyCampaign([$segment], [], 'email');
    $this->actingAs($this->owner)->postJson($this->api('/'.$email->publicId().'/wait-for-meta'))->assertUnprocessable()->assertJsonValidationErrors('channel');
});

it('editar una campaña que espera la devuelve a borrador; la revisión de otra plantilla no despierta a nadie sin campañas en espera', function () {
    Queue::fake([ReleaseAwaitingCampaignsJob::class]);
    [$campaign, $waId] = pendingCampaign($this);
    $id = $campaign->publicId();
    setMetaStatus($this, $waId, 'PENDING'); // sin cambio de estado
    $this->actingAs($this->owner)->postJson($this->api("/$id/wait-for-meta"))->assertOk();
    setMetaStatus($this, $waId, 'IN_APPEAL');
    Queue::assertPushed(ReleaseAwaitingCampaignsJob::class, 1);

    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['name' => 'Otra'])->assertOk()->assertJsonPath('status', 'draft')->assertJsonPath('meta_wait', null);

    // «Dejar de esperar» del asistente: un cambio vacío también la devuelve a borrador.
    $this->actingAs($this->owner)->postJson($this->api("/$id/wait-for-meta"))->assertOk()->assertJsonPath('status', 'awaiting_meta');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), [])->assertOk()->assertJsonPath('status', 'draft')->assertJsonPath('meta_wait', null);
    setMetaStatus($this, $waId, 'APPROVED');
    Queue::assertPushed(ReleaseAwaitingCampaignsJob::class, 1);

    // Quien solo mira no la deja esperando.
    $agent = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($agent)->postJson($this->api("/$id/wait-for-meta"))->assertForbidden();
});
