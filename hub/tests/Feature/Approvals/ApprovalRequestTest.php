<?php

use App\Domain\Approvals\Actions\AnswerApproval;
use App\Domain\Approvals\Jobs\TellRequester;
use App\Domain\Approvals\Mail\ApprovalMail;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Approvals\ApprovalFixtures;
use Tests\Feature\Campaigns\PaceFixtures;

/*
 * Pedir la aprobación (0.94.0, docs/diseno/para-la-agencia.md §3): a quién, cómo le llega, varias en un solo enlace, y qué pasa al aprobarla.
 */

uses(ApprovalFixtures::class, PaceFixtures::class);

beforeEach(function () {
    $this->approvalWorld();
});

function apqAnswer(object $test, ApprovalRequest $request, ?array $only = null): array
{
    $request = $test->inWs(fn () => ApprovalRequest::query()->with('items.campaign', 'items.request')->find($request->id));
    $items = $request->items->filter(fn (ApprovalItem $i) => $only === null || in_array($i->campaign_id, array_column($only, 'id'), true));

    return $test->inWs(fn () => app(AnswerApproval::class)->approve($test->ws, $request, $items->mapWithKeys(fn (ApprovalItem $i) => [$i->id => $i->fingerprint])->all(), 'Laura Gómez', null, 'Celular'));
}

it('a alguien sin cuenta le llega un correo de la plataforma con su enlace, y su contacto queda cifrado', function () {
    Mail::fake();
    $campaign = $this->apqCampaign('Rebajas de enero');
    $res = $this->apqPost([$campaign], ['name' => '  Laura   Gómez ', 'channel' => 'email', 'contact' => 'Laura@Ejemplo.com'])->assertCreated();

    expect($res->json('person'))->toBe('Laura Gómez')
        ->and($res->json('sent_at'))->not->toBeNull()
        ->and($res->json('share.contact'))->toBe('laura@ejemplo.com')
        ->and($res->json('share.whatsapp'))->toBeNull()
        ->and($res->json('items.0.status'))->toBe('waiting');
    $link = (string) $res->json('share.link');
    expect($link)->toMatch('#/p/[^/]+/aprobar/[0-9A-Za-z]{64}$#');
    Mail::assertQueued(ApprovalMail::class, fn (ApprovalMail $m) => $m->hasTo('laura@ejemplo.com') && $m->url === $link
        && $m->title === 'Camila te pide aprobar una campaña de Café La Montaña' && $m->hasReplyTo($this->owner->email));

    $row = DB::table('approval_requests')->first();
    expect($row->approver_contact)->not->toContain('laura')->and($row->approver_name)->not->toContain('Laura')
        ->and($row->link_hash)->toBe(hash('sha256', basename($link)))
        ->and(DB::table('approval_requests')->whereRaw('CAST(approver_contact AS CHAR) LIKE ?', ['%'.basename($link).'%'])->exists())->toBeFalse();
    // En el registro queda que se pidió, sin su nombre ni su correo.
    $log = DB::table('audit_logs')->where('action', 'campaign.approval_requested')->value('changes');
    expect($log)->not->toContain('Laura')->and($log)->toContain('"channel":"email"');
});

it('el correo dice quién la pide, cuál es, a cuántas personas y hasta cuándo se puede responder', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign], ['name' => 'Laura', 'channel' => 'whatsapp', 'contact' => '3001234567']);
    Mail::fake();
    $this->inWs(fn () => $request->forceFill(['channel' => 'email', 'approver_contact' => 'laura@ejemplo.com'])->save());
    $this->actingAs($this->owner)->postJson($this->apqApi('approvals/'.$request->publicId().'/resend'))->assertOk();

    $html = null;
    Mail::assertQueued(ApprovalMail::class, function (ApprovalMail $m) use (&$html): bool {
        $html = $m->render();

        return true;
    });
    $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $html))));
    expect($text)->toContain('Hola, Laura')
        ->and($text)->toContain('Camila Rojas preparó esta campaña de Café La Montaña y necesita tu aprobación.')
        ->and($text)->toContain('Oferta')
        ->and($text)->toContain('Correo · unas 2 personas · jueves 26 de noviembre a las 10:00 a. m.')
        ->and($text)->toContain('Responde antes del jueves 26 de noviembre a las 10:00 a. m.: sin tu aprobación no sale.');
});

it('por WhatsApp no sale nada del número del negocio: queda el mensaje listo para mandarlo', function () {
    Mail::fake();
    $campaign = $this->apqCampaign(channel: 'whatsapp');
    $res = $this->apqPost([$campaign], ['name' => 'Laura Gómez', 'channel' => 'whatsapp', 'contact' => '300 123 4567'])->assertCreated();

    expect($res->json('share.contact'))->toBe('+57 300 1234567')
        ->and($res->json('share.whatsapp'))->toStartWith('https://wa.me/573001234567?text=')
        ->and($res->json('share.text'))->toContain('Hola, Laura. Te dejé lista una campaña de Café La Montaña')
        ->and($res->json('share.text'))->toContain($res->json('share.link'))
        ->and($res->json('sent_at'))->toBeNull();
    Mail::assertNothingQueued();
    expect(DB::table('messages')->count())->toBe(0);
});

it('a alguien del equipo le llega a su campana, su celular y su correo, sin la clave en la campana', function () {
    Queue::fake([DeliverTeamNotice::class]);
    $pedro = $this->apqMember();
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign], ['user' => $pedro->publicId()]);

    Queue::assertPushed(DeliverTeamNotice::class, function (DeliverTeamNotice $job) use ($pedro, $request): bool {
        $n = $job->notice;

        return $n['kind'] === 'campaign.approval_asked' && $n['group'] === 'campaigns' && $n['userIds'] === [$pedro->id] && $n['path'] === 'aprobar/'.$request->publicId()
            && str_contains((string) $n['mailLink']['url'], '/aprobar/') && $n['title'] === 'Camila te pide aprobar una campaña de Café La Montaña';
    });
    // Pedro la ve y la aprueba en la app, con su rol de solo ver.
    $seen = $this->actingAs($pedro)->getJson($this->apqApi('approvals/'.$request->publicId()))->assertOk();
    expect($seen->json('can_answer'))->toBeTrue()->and($seen->json('share'))->toBeNull();
    $this->actingAs($pedro)->postJson($this->apqApi('approvals/'.$request->publicId().'/answer'), ['approve' => [$seen->json('items.0.id') => $seen->json('items.0.fingerprint')]])->assertOk()
        ->assertJsonPath('items.0.status', 'approved')->assertJsonPath('items.0.answered_name', 'Pedro Páez')->assertJsonPath('can_answer', false);
    expect($campaign->refresh()->status)->toBe(Campaign::SCHEDULED);
});

it('cuatro campañas en un enlace: se aprueban dos y las otras dos siguen esperando', function () {
    $campaigns = array_map(fn (int $i) => $this->apqCampaign('Semana '.$i, ['send_at' => "2026-12-0{$i}T15:00:00Z"]), [4, 2, 1, 3]);
    $request = $this->apqAsk($campaigns);
    expect($request->items->map(fn (ApprovalItem $i) => $i->campaign->name)->all())->toBe(['Semana 1', 'Semana 2', 'Semana 3', 'Semana 4'])
        ->and($request->expires_at->toIso8601ZuluString())->toBe('2026-12-04T15:00:00Z');

    apqAnswer($this, $request, [$campaigns[1], $campaigns[2]]);
    expect(array_map(fn (Campaign $c) => $c->refresh()->status, $campaigns))->toBe(['draft', 'scheduled', 'scheduled', 'draft']);
    $list = $this->actingAs($this->owner)->getJson($this->api())->assertOk();
    $byName = collect($list->json('data'))->keyBy('name');
    expect($byName['Semana 3']['approval']['status'])->toBe('waiting')->and($byName['Semana 3']['approval']['who'])->toBe('Laura')
        ->and($byName['Semana 1']['approval']['status'])->toBe('approved');
    $calendar = $this->actingAs($this->owner)->getJson($this->api('/calendar?year=2026'))->assertOk();
    expect(collect($calendar->json('campaigns'))->firstWhere('name', 'Semana 4')['approval']['status'])->toBe('waiting');
});

it('no se pide aprobar algo que no va a poder salir, y dice qué le falta a cada una', function () {
    $lista = $this->apqCampaign('Lista');
    $tarde = $this->apqCampaign('Tarde', ['send_at' => '2026-11-23T15:05:00Z']);
    $nadie = $this->apqCampaign('Nadie', contacts: [$this->contact('Sin permiso', [])]);
    $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Vacía', 'channel' => 'email'])->json('id');
    $vacia = $this->inWs(fn () => Campaign::findByPublicId($id));

    $res = $this->apqPost([$lista, $tarde, $vacia])->assertUnprocessable();
    expect($res->json('errors.campaigns'))->toHaveCount(2)
        ->and($res->json('errors.campaigns.0'))->toStartWith('«Tarde»: Sale en menos de 10 minutos.')
        ->and($res->json('errors.campaigns.1'))->toStartWith('«Vacía»: Elige');
    expect($this->apqPost([$nadie])->assertUnprocessable()->json('errors.campaigns.0'))->toBe('Hoy no la recibiría nadie. Revisa a quién va.')
        ->and(DB::table('approval_requests')->count())->toBe(0);

    $options = $this->actingAs($this->owner)->getJson($this->apqApi('approvals/options?campaigns[]='.$lista->publicId().'&campaigns[]='.$tarde->publicId()))->assertOk();
    expect($options->json('campaigns.0.problem'))->toBeNull()->and($options->json('campaigns.0.reminder'))->toBeTrue()
        ->and($options->json('campaigns.1.problem'))->toStartWith('Sale en menos de');
});

it('con un ritmo con el que tarda más de cuatro meses no se pide: primero se arregla', function () {
    $campaign = $this->readyCampaign([$this->crowd(700, channel: 'email')], ['send_mode' => 'scheduled', 'send_at' => '2026-11-26T15:00:00Z', 'pace' => ['size' => 5, 'every' => 1440, 'hours' => 'legal']], 'email');

    expect($this->apqPost([$campaign])->assertUnprocessable()->json('errors.campaigns.0'))->toStartWith('Con este ritmo la campaña tarda más de cuatro meses.')
        ->and(DB::table('approval_requests')->count())->toBe(0);
});

it('un WhatsApp cambiado aquí y sin mandar a Meta no se pide: saldría el de antes', function () {
    $campaign = $this->apqCampaign(channel: 'whatsapp');
    DB::table('templates')->where('campaign_id', $campaign->id)->update(['body_text' => 'Hola {{ contacto.nombre }}, texto nuevo']);
    expect($this->apqPost([$campaign])->assertUnprocessable()->json('errors.campaigns.0'))->toContain('todavía no lo mandas a Meta');
});

it('se puede pedir mientras Meta la revisa: al aprobarla espera a Meta y sale sola', function () {
    $campaign = $this->apqCampaign(channel: 'whatsapp');
    $this->apqMeta($campaign, status: 'PENDING');
    $options = $this->actingAs($this->owner)->getJson($this->apqApi('approvals/options?campaigns[]='.$campaign->publicId()))->assertOk();
    expect($options->json('campaigns.0.waits_meta'))->toBeTrue();
    $request = $this->apqAsk([$campaign]);
    apqAnswer($this, $request);
    expect($campaign->refresh()->status)->toBe(Campaign::AWAITING_META)->and($this->apqState($campaign)->outcome)->toBe(ApprovalItem::WAITING_META);

    $wa = DB::table('templates')->where('campaign_id', $campaign->id)->value('wa_template_id');
    $this->inWs(fn () => WaTemplate::query()->findOrFail($wa)->forceFill(['status' => 'APPROVED'])->save());
    expect($campaign->refresh()->status)->toBe(Campaign::SCHEDULED)->and($this->apqState($campaign)->status)->toBe(ApprovalItem::APPROVED);
});

it('si Meta responde después de la fecha que aprobó, no sale en otra', function () {
    $campaign = $this->apqCampaign(channel: 'whatsapp');
    $this->apqMeta($campaign, status: 'PENDING');
    apqAnswer($this, $this->apqAsk([$campaign]));
    $this->travelTo('2026-11-26 16:00:00');
    $wa = DB::table('templates')->where('campaign_id', $campaign->id)->value('wa_template_id');
    $this->inWs(fn () => WaTemplate::query()->findOrFail($wa)->forceFill(['status' => 'APPROVED'])->save());

    expect($campaign->refresh()->status)->toBe(Campaign::DRAFT)
        ->and($campaign->meta_wait['message'])->toContain('después de la fecha que aprobó Laura');
});

it('si algo la frena al aprobarla, se le cuenta a quien la pidió y no a quien aprobó', function () {
    Queue::fake([TellRequester::class]);
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $this->inWs(fn () => ChannelAccount::query()->where('channel', 'email')->update(['status' => 'disconnected']));

    expect(array_values(apqAnswer($this, $request)))->toBe([AnswerApproval::DONE])
        ->and($campaign->refresh()->status)->toBe(Campaign::DRAFT);
    $item = $this->apqState($campaign);
    expect($item->status)->toBe(ApprovalItem::APPROVED)->and($item->outcome)->toBe(ApprovalItem::HELD)->and($item->outcome_note)->toContain('Conecta tu correo');
    Queue::assertPushed(TellRequester::class, fn (TellRequester $j) => $j->userId === $this->owner->id && $j->notice['kind'] === 'campaign.approval_approved'
        && str_contains((string) $j->notice['body'], 'No quedó programada: Conecta tu correo'));
});

it('no se la puede pedir a sí misma, y con la regla prendida solo a quien aprueba en este negocio', function () {
    $campaign = $this->apqCampaign();
    $pedro = $this->apqMember();
    expect($this->apqPost([$campaign], ['user' => $this->owner->publicId()])->assertUnprocessable()->json('errors.to.0'))->toContain('No te la puedes pedir a ti');

    $marta = $this->apqMember('Marta Vélez', WorkspaceRole::Marketing);
    $this->apqRule(true, [$pedro], ['name' => 'Laura Gómez', 'channel' => 'whatsapp', 'contact' => '+57 300 123 4567']);
    $options = $this->actingAs($marta)->getJson($this->apqApi('approvals/options?campaigns[]='.$campaign->publicId()))->assertOk();
    expect(array_column($options->json('people'), 'name'))->toBe(['Camila Rojas', 'Pedro Páez'])
        ->and($options->json('guests'))->toBe([['contact' => '+57 300 1234567', 'name' => 'Laura Gómez', 'channel' => 'whatsapp']])
        ->and($options->json('only_these'))->toBeTrue();
    $this->apqPost([$campaign], ['name' => 'Otra persona', 'channel' => 'email', 'contact' => 'otra@ejemplo.com'], by: $marta)->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->apqPost([$campaign], ['name' => 'Laura Gómez', 'channel' => 'whatsapp', 'contact' => '3001234567'], by: $marta)->assertCreated();
});

it('pedirla otra vez reemplaza la de antes, y anularla deja de esperar', function () {
    $campaign = $this->apqCampaign();
    $first = $this->apqAsk([$campaign]);
    $second = $this->apqAsk([$campaign], ['name' => 'Marta', 'channel' => 'whatsapp', 'contact' => '3109876543']);
    expect($first->refresh()->items[0]->refresh()->status)->toBe(ApprovalItem::CANCELLED)
        ->and($this->apqState($campaign)->request_id)->toBe($second->id)
        ->and($second->items[0]->previous_id)->toBeNull(); // a otra persona no se le cuenta lo que vio la primera
    expect(array_values(apqAnswer($this, $first)))->toBe([AnswerApproval::CLOSED]);

    $this->actingAs($this->owner)->postJson($this->apqApi('approvals/'.$second->publicId().'/cancel'))->assertOk();
    expect($this->apqState($campaign))->toBeNull()
        ->and(array_values(apqAnswer($this, $second)))->toBe([AnswerApproval::CLOSED]);
    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/schedule'))->assertOk();
    // La historia queda completa.
    $history = $this->actingAs($this->owner)->getJson($this->apqApi('campaigns/'.$campaign->publicId().'/approvals'))->assertOk();
    expect(array_column($history->json('data'), 'status'))->toBe(['cancelled', 'cancelled']);
});

it('una aprobada que sigue igual no se vuelve a pedir ni se puede quitar', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign], onApprove: 'notify');
    apqAnswer($this, $request);
    expect($this->apqPost([$campaign])->assertUnprocessable()->json('errors.campaigns.0'))->toBe('Laura ya la aprobó. Prográmala.');
    $this->actingAs($this->owner)->postJson($this->apqApi('approvals/'.$request->publicId().'/cancel'), ['campaign' => $campaign->publicId()])->assertUnprocessable();
});

it('pedir un cambio la deja sin aprobar, y la que se pide después muestra qué cambió', function () {
    Queue::fake([TellRequester::class]);
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $item = $request->items[0]->load('campaign', 'request');
    $this->inWs(fn () => app(AnswerApproval::class)->askChange($this->ws, $item, $item->fingerprint, 'Pon que es hasta agotar existencias', 'Laura Gómez', null, 'Celular'));

    expect(DB::table('approval_items')->value('comment'))->not->toContain('agotar');
    Queue::assertPushed(TellRequester::class, fn (TellRequester $j) => $j->notice['kind'] === 'campaign.approval_changes' && $j->notice['body'] === 'Pon que es hasta agotar existencias'
        && $j->notice['title'] === 'Laura pidió un cambio en «Rebajas»');
    $state = $this->actingAs($this->owner)->getJson($this->api('/'.$campaign->publicId()))->json('approval');
    expect($state['status'])->toBe('changes')->and($state['message'])->toBe('Laura pidió un cambio antes de aprobarla: «Pon que es hasta agotar existencias». Hazlo y pídela otra vez.');

    $template = 'tpl_'.DB::table('templates')->where('campaign_id', $campaign->id)->value('id');
    $this->actingAs($this->owner)->patchJson($this->apqApi('templates/'.$template), ['subject' => 'Hasta agotar existencias'])->assertOk();
    $res = $this->apqPost([$campaign])->assertCreated();
    expect($res->json('items.0.changes'))->toBe([['label' => 'El asunto', 'before' => 'Oferta', 'after' => 'Hasta agotar existencias']]);
});

it('al borrar la campaña se borra también a quién se le pidió', function () {
    $campaign = $this->apqCampaign();
    $this->apqAsk([$campaign]);
    $this->actingAs($this->owner)->deleteJson($this->api('/'.$campaign->publicId()))->assertOk();
    expect(DB::table('approval_requests')->count())->toBe(0)->and(DB::table('approval_items')->count())->toBe(0);
});
