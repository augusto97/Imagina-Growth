<?php

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\PurgeClosedWorkspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/*
 * «Cerrar este negocio» (0.34.0, A14): cerrar, volver a abrir y borrar tocan solo el negocio propio. El dueño de un
 * negocio no cierra el de otro, y el borrado a los 60 días no toca nada de los demás.
 */

beforeEach(function () {
    $this->travelTo(now()->setDate(2027, 1, 12)->setTime(10, 0));
});

it('el dueño de un negocio no puede cerrar ni volver a abrir el de otro', function () {
    $ownerA = $this->userWith2fa();
    $wsA = $this->workspaceFor($ownerA, 'Negocio A');
    $ownerB = $this->userWith2fa();
    $wsB = $this->workspaceFor($ownerB, 'Negocio B');
    [$siteB] = $this->connectedSite($wsB);

    $this->actingAs($ownerA)->postJson('/api/w/'.$wsB->publicId().'/close', ['confirm_name' => 'Negocio B'])->assertNotFound();
    $this->actingAs($ownerA)->postJson('/api/w/'.$wsB->publicId().'/reopen')->assertNotFound();

    expect($wsB->fresh()?->status)->toBe('active')
        ->and($siteB->fresh()?->status)->toBe(Site::STATUS_CONNECTED);
});

it('cerrar un negocio no desconecta los sitios ni detiene los envíos de otro', function () {
    $ownerA = $this->userWith2fa();
    $wsA = $this->workspaceFor($ownerA, 'Negocio A');
    $this->connectedSite($wsA);
    $ownerB = $this->userWith2fa();
    $wsB = $this->workspaceFor($ownerB, 'Negocio B');
    [$siteB] = $this->connectedSite($wsB);

    $this->actingAs($ownerA)->postJson('/api/w/'.$wsA->publicId().'/close', ['confirm_name' => 'Negocio A'])->assertOk();

    expect($siteB->fresh()?->status)->toBe(Site::STATUS_CONNECTED);

    $policy = app(SendPolicy::class);
    $decide = function ($ws) use ($policy): PolicyDecision {
        return app(CurrentWorkspace::class)->run($ws, function () use ($ws, $policy) {
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']);

            return $policy->check(new PolicyRequest($ws->fresh() ?? $ws, $contact, Channel::WhatsApp, MessageKind::Service, 'inbox'));
        });
    };

    expect($decide($wsA)->reason)->toBe(PolicyDecision::WORKSPACE_CLOSED)
        ->and($decide($wsB)->reason)->not->toBe(PolicyDecision::WORKSPACE_CLOSED);
});

it('el borrado a los 60 días no toca los datos de otro negocio', function () {
    $ownerA = $this->userWith2fa();
    $wsA = $this->workspaceFor($ownerA, 'Negocio A');
    $this->connectedSite($wsA);
    $ownerB = $this->userWith2fa();
    $wsB = $this->workspaceFor($ownerB, 'Negocio B');
    [$siteB] = $this->connectedSite($wsB);
    foreach ([$wsA, $wsB] as $ws) {
        app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']));
    }

    $this->actingAs($ownerA)->postJson('/api/w/'.$wsA->publicId().'/close', ['confirm_name' => 'Negocio A'])->assertOk();
    $this->travel(61)->days();

    expect(app(PurgeClosedWorkspace::class)->handle($wsA->fresh() ?? $wsA))->not->toBeNull()
        ->and(DB::table('workspaces')->where('id', $wsA->id)->exists())->toBeFalse()
        ->and(DB::table('contacts')->where('workspace_id', $wsA->id)->count())->toBe(0)
        ->and(DB::table('workspaces')->where('id', $wsB->id)->exists())->toBeTrue()
        ->and(DB::table('contacts')->where('workspace_id', $wsB->id)->count())->toBe(1)
        ->and(DB::table('sites')->where('id', $siteB->id)->exists())->toBeTrue()
        ->and(DB::table('workspace_user')->where('workspace_id', $wsB->id)->count())->toBeGreaterThan(0);
});
