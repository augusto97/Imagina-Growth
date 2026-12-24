<?php

declare(strict_types=1);

use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Workspaces\Actions\PurgeClosedWorkspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Approvals\ApprovalFixtures;

uses(ApprovalFixtures::class);

/*
 * Lo que se guarda de quien aprueba (0.94.0, docs/cumplimiento.md §10): cómo escribirle, lo justo para volver a pedirle; la prueba, lo que
 * duran los mensajes; y con el negocio se va todo.
 */

beforeEach(fn () => $this->approvalWorld());

it('su correo o su WhatsApp se borran a los 90 días de vencer el enlace; la prueba queda y se va a los 24 meses', function () {
    $request = $this->apqAsk([$this->apqCampaign()]);
    $row = fn () => DB::table('approval_requests')->where('id', $request->id)->first();
    $purge = fn () => $this->artisan('igr:retention:purge')->assertSuccessful();

    $this->travelTo($request->expires_at->copy()->addDays(89));
    // Vencida desde que llegó su hora, como cada minuto.
    $this->artisan('igr:approvals:tick')->assertSuccessful();
    $purge();
    expect($row()->approver_contact)->not->toBeNull();

    $this->travelTo($request->expires_at->copy()->addDays(91));
    $this->artisan('igr:retention:purge', ['--dry-run' => true])->assertSuccessful()->expectsOutputToContain('approval_contacts: 1');
    expect($row()->approver_contact)->not->toBeNull();
    $purge();
    // El nombre es la prueba: queda con lo que vio.
    expect($row()->approver_contact)->toBeNull()->and($row()->approver_name)->not->toBeNull()
        ->and(DB::table('approval_items')->where('request_id', $request->id)->count())->toBe(1);
    $this->actingAs($this->owner)->getJson($this->apqApi('approvals/'.$request->publicId()))->assertOk()->assertJsonPath('person', 'Laura Gómez')->assertJsonPath('share', null);

    $this->travelTo($request->created_at->copy()->addDays(731));
    $purge();
    expect($row())->toBeNull()->and(DB::table('approval_items')->where('request_id', $request->id)->count())->toBe(0);
});

it('un pedido viejo con una campaña que todavía no llega a su fecha no se borra', function () {
    $request = $this->apqAsk([$this->apqCampaign()]);
    DB::table('approval_requests')->where('id', $request->id)->update(['created_at' => now()->subDays(800)]);
    DB::table('approval_items')->where('request_id', $request->id)->update(['created_at' => now()->subDays(800)]);
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect($this->inWs(fn () => ApprovalRequest::query()->count()))->toBe(1)->and($this->inWs(fn () => ApprovalItem::query()->count()))->toBe(1);
});

it('al cerrar el negocio se borran los pedidos y lo que vio cada quien', function () {
    $this->apqAsk([$this->apqCampaign()]);
    $this->actingAs($this->owner)->postJson($this->apqApi('close'), ['confirm_name' => $this->ws->name])->assertOk();
    $this->travel(61)->days();
    app(PurgeClosedWorkspace::class)->handle($this->ws->refresh());
    expect(DB::table('approval_requests')->count())->toBe(0)->and(DB::table('approval_items')->count())->toBe(0);
});
