<?php

use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalLink;
use App\Domain\Approvals\Support\CurrentApproval;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Approvals\ApprovalFixtures;

/*
 * Aprobar una campaña con un enlace (0.94.0): nadie ve, responde ni anula las de otro espacio de trabajo, y el enlace de un negocio no abre nada
 * en la dirección de otro.
 */

uses(ApprovalFixtures::class);

beforeEach(function () {
    $this->approvalWorld();
    $this->campaign = $this->apqCampaign();
    $this->request = $this->apqAsk([$this->campaign]);
    $this->other = $this->userWith2fa();
    $this->otherWs = $this->workspaceFor($this->other, 'Pinturas La 14');
});

it('un pedido de otro negocio no se ve, no se responde ni se anula', function () {
    $id = $this->request->publicId();
    $item = $this->request->items[0];
    foreach ([$this->otherWs->publicId(), $this->ws->publicId()] as $ws) {
        $this->actingAs($this->other)->getJson("/api/w/$ws/approvals/$id")->assertNotFound();
        $this->actingAs($this->other)->getJson("/api/w/$ws/approvals/copies/{$item->publicId()}")->assertNotFound();
        $this->actingAs($this->other)->getJson("/api/w/$ws/campaigns/{$this->campaign->publicId()}/approvals")->assertNotFound();
        $this->actingAs($this->other)->getJson("/api/w/$ws/approvals/options?campaigns[]={$this->campaign->publicId()}")->assertNotFound();
        $this->actingAs($this->other)->postJson("/api/w/$ws/approvals/$id/answer", ['approve' => [$item->publicId() => $item->fingerprint]])->assertNotFound();
        $this->actingAs($this->other)->postJson("/api/w/$ws/approvals/$id/cancel")->assertNotFound();
        $this->actingAs($this->other)->postJson("/api/w/$ws/approvals/$id/resend")->assertNotFound();
        $this->actingAs($this->other)->postJson("/api/w/$ws/approvals", ['campaigns' => [$this->campaign->publicId()], 'to' => ['name' => 'Yo', 'channel' => 'email', 'contact' => 'yo@ejemplo.com'], 'on_approve' => 'send'])->assertNotFound();
    }
    expect(DB::table('approval_items')->where('id', $item->id)->value('status'))->toBe('waiting')
        ->and(DB::table('approval_requests')->count())->toBe(1);
});

it('alguien de otro negocio no puede ser quien aprueba, ni se ve en la lista', function () {
    $this->apqPost([$this->campaign], ['user' => $this->other->publicId()])->assertUnprocessable()->assertJsonValidationErrors('to.user');
    $options = $this->actingAs($this->owner)->getJson($this->apqApi('approvals/options?campaigns[]='.$this->campaign->publicId()))->assertOk();
    expect($options->json('people'))->toBe([]);
    $this->actingAs($this->owner)->putJson($this->apqApi('approvals/rule'), ['required' => true, 'users' => [$this->other->publicId()], 'guest' => null])->assertOk()->assertJsonPath('approvers', ['Camila Rojas']);
});

it('la clave de un enlace solo sirve en su negocio, y sin firma no abre', function () {
    $token = $this->inWs(fn () => ApprovalLink::token($this->ws->id, $this->request->id));
    expect($this->inWs(fn () => ApprovalLink::find($token)?->id))->toBe($this->request->id)
        ->and($this->inWs(fn () => ApprovalLink::find($token), $this->otherWs))->toBeNull()
        ->and($this->inWs(fn () => ApprovalLink::find(substr($token, 0, -1).(str_ends_with($token, 'a') ? 'b' : 'a'))))->toBeNull()
        ->and($this->inWs(fn () => ApprovalLink::find($this->request->id.str_repeat('0', 38))))->toBeNull();
});

it('las consultas de un negocio no traen las aprobaciones de otro', function () {
    expect($this->inWs(fn () => ApprovalRequest::query()->count(), $this->otherWs))->toBe(0)
        ->and($this->inWs(fn () => ApprovalItem::query()->count(), $this->otherWs))->toBe(0)
        ->and($this->inWs(fn () => CurrentApproval::of($this->campaign->id), $this->otherWs))->toBeNull();
});
