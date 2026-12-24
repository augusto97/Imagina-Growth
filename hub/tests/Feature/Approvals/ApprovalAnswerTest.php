<?php

use App\Domain\Approvals\Actions\AnswerApproval;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Approvals\ApprovalFixtures;

/* Responder en la app (0.94.0): quién puede, qué pasa si alguien la edita en ese instante y qué queda para probarlo después. */

uses(ApprovalFixtures::class);

beforeEach(function () {
    $this->approvalWorld();
    $this->pedro = $this->apqMember();
    $this->campaign = $this->apqCampaign();
    $this->request = $this->apqAsk([$this->campaign], ['user' => $this->pedro->publicId()]);
    $this->item = $this->request->items[0];
});

function apqReply(object $test, $who, array $data)
{
    return $test->actingAs($who)->postJson($test->apqApi('approvals/'.$test->request->publicId().'/answer'), $data);
}

it('si la cambian mientras la aprueba, no se aprueba ni sale una mezcla: ve qué pasó', function () {
    $seen = ['approve' => [$this->item->publicId() => $this->item->fingerprint]];
    $template = 'tpl_'.DB::table('templates')->where('campaign_id', $this->campaign->id)->value('id');
    $this->actingAs($this->owner)->patchJson($this->apqApi('templates/'.$template), ['subject' => 'Otra oferta'])->assertOk();

    $res = apqReply($this, $this->pedro, $seen)->assertOk();
    expect($res->json('results.'.$this->item->publicId()))->toBe(AnswerApproval::CHANGED)
        ->and($res->json('items.0.status'))->toBe('outdated')->and($res->json('items.0.dated'))->toBeTrue()
        ->and($res->json('items.0.changed'))->toBe('el asunto')
        ->and($this->campaign->refresh()->status)->toBe(Campaign::DRAFT);
});

it('un cambio por fuera de la app, o una huella que no es, tampoco pasa', function () {
    DB::table('templates')->where('campaign_id', $this->campaign->id)->update(['subject' => 'Cambiado por fuera']);
    expect(apqReply($this, $this->pedro, ['approve' => [$this->item->publicId() => $this->item->fingerprint]])->assertOk()->json('results.'.$this->item->publicId()))->toBe(AnswerApproval::CHANGED);

    $otra = $this->apqCampaign('Otra');
    $this->request = $this->apqAsk([$otra], ['user' => $this->pedro->publicId()]);
    $item = $this->request->items[0]->publicId();
    expect(apqReply($this, $this->pedro, ['approve' => [$item => str_repeat('a', 64)]])->assertOk()->json('results.'.$item))->toBe(AnswerApproval::CHANGED)
        ->and($otra->refresh()->status)->toBe(Campaign::DRAFT);
    // La buena sigue esperando respuesta: una huella cambiada a mano no la tumba.
    expect(apqReply($this, $this->pedro, ['approve' => [$item => $this->request->items[0]->fingerprint]])->assertOk()->json('results.'.$item))->toBe(AnswerApproval::DONE);
});

it('responder dos veces da lo mismo, y después de aprobar no se puede pedir un cambio', function () {
    $yes = ['approve' => [$this->item->publicId() => $this->item->fingerprint]];
    apqReply($this, $this->pedro, $yes)->assertOk()->assertJsonPath('results.'.$this->item->publicId(), AnswerApproval::DONE);
    apqReply($this, $this->pedro, $yes)->assertOk()->assertJsonPath('results.'.$this->item->publicId(), AnswerApproval::ALREADY);
    apqReply($this, $this->pedro, ['change' => $this->item->publicId(), 'seen' => $this->item->fingerprint, 'comment' => 'Mejor no'])->assertOk()
        ->assertJsonPath('results.'.$this->item->publicId(), AnswerApproval::ALREADY)->assertJsonPath('items.0.status', 'approved')->assertJsonPath('items.0.comment', null);
    expect($this->campaign->refresh()->status)->toBe(Campaign::SCHEDULED)
        ->and(DB::table('audit_logs')->where('action', 'campaign.approval_approved')->count())->toBe(1);
});

it('solo responde la persona a la que se le pidió y, con la regla prendida, quien aprueba en el negocio', function () {
    $marta = $this->apqMember('Marta Vélez', WorkspaceRole::Marketing);
    $otro = $this->apqMember('Otro del equipo');
    $yes = ['approve' => [$this->item->publicId() => $this->item->fingerprint]];
    apqReply($this, $marta, $yes)->assertForbidden();
    apqReply($this, $otro, $yes)->assertForbidden();
    $this->actingAs($otro)->getJson($this->apqApi('approvals/'.$this->request->publicId()))->assertForbidden();
    // Quien maneja las campañas la ve, con el enlace para volver a mandarla.
    expect($this->actingAs($marta)->getJson($this->apqApi('approvals/'.$this->request->publicId()))->assertOk()->json('share.link'))->toContain('/aprobar/');
    apqReply($this, $this->owner, $yes)->assertForbidden();
    $this->apqRule();
    apqReply($this, $this->owner, $yes)->assertOk()->assertJsonPath('items.0.answered_name', 'Camila Rojas');
});

it('pedir un cambio exige decir cuál, y lo largo se corta en un límite que se dice', function () {
    $base = ['change' => $this->item->publicId(), 'seen' => $this->item->fingerprint];
    apqReply($this, $this->pedro, $base + ['comment' => '   '])->assertUnprocessable()->assertJsonValidationErrors('comment');
    apqReply($this, $this->pedro, $base + ['comment' => str_repeat('a', 1001)])->assertUnprocessable()->assertJsonValidationErrors('comment');
    apqReply($this, $this->pedro, [])->assertUnprocessable();
    expect($this->item->refresh()->status)->toBe(ApprovalItem::WAITING);
});

it('la prueba queda aunque después cambie la campaña: quién, cuándo, desde dónde y lo que vio', function () {
    $this->travelTo('2026-11-24 21:12:00');
    $this->actingAs($this->pedro)->withHeaders(['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36'])
        ->withServerVariables(['REMOTE_ADDR' => '190.24.55.77'])
        ->postJson($this->apqApi('approvals/'.$this->request->publicId().'/answer'), ['approve' => [$this->item->publicId() => $this->item->fingerprint]])->assertOk();
    $template = 'tpl_'.DB::table('templates')->where('campaign_id', $this->campaign->id)->value('id');
    $this->actingAs($this->owner)->patchJson($this->apqApi('templates/'.$template), ['subject' => 'Otra oferta'])->assertOk();

    $proof = $this->actingAs($this->owner)->getJson($this->apqApi('approvals/copies/'.$this->item->publicId()))->assertOk();
    expect($proof->json('person'))->toBe('Pedro Páez')->and($proof->json('answered_name'))->toBe('Pedro Páez')
        ->and($proof->json('answered_at'))->toStartWith('2026-11-24T21:12:00')
        ->and($proof->json('answered_from'))->toBe('Celular · Android · Chrome · red 190.24.x.x')
        ->and($proof->json('versions.0.message.subject'))->toBe('Oferta')
        ->and($proof->json('status'))->toBe('outdated')->and($proof->json('changed'))->toBe('el asunto')
        ->and((string) DB::table('approval_items')->value('answered_from'))->not->toContain('55.77');
});

it('si la programa quien aprueba en el negocio, el pedido de antes ya no aprueba nada', function () {
    $this->apqRule();
    $this->actingAs($this->owner)->postJson($this->api('/'.$this->campaign->publicId().'/review'))->assertOk();
    $this->actingAs($this->owner)->postJson($this->api('/'.$this->campaign->publicId().'/schedule'))->assertOk()->assertJsonPath('approval.who', 'Camila');
    $yes = ['approve' => [$this->item->publicId() => $this->item->fingerprint]];
    apqReply($this, $this->pedro, $yes)->assertOk()->assertJsonPath('results.'.$this->item->publicId(), AnswerApproval::CLOSED)->assertJsonPath('items.0.status', 'cancelled');
});
