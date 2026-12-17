<?php

use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\IssueInvoice;
use App\Domain\Billing\Models\PlanChangeRequest;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

/*
 * 0.67.0 (auditoría de seguridad, informe D): facturación de las cuentas de agencia (D3), las personas de una
 * automatización (D5), lo cobrado por las pasarelas (D7.2) y el diagnóstico del sitio (D7.6).
 */

it('el dueño de un cliente de agencia no ve ni toca la facturación de la agencia (D3)', function () {
    Storage::fake('local');
    Mail::fake();
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $w = AgencyWorld::make($this);
    $invoice = app(IssueInvoice::class)->handle($w->agency, '2026-11', [['concept' => 'Plan', 'quantity' => 1, 'unit_price' => 49]], 'USD');
    app(InvoiceLifecycle::class)->send($invoice);
    $invoice->refresh();

    // La dueña del cliente: ve su plan y su uso, no las facturas de la agencia, ni el PDF, ni pide planes por ella.
    $this->actingAs($w->clientOwnerA)->getJson($w->api($w->a, 'billing'))->assertOk()
        ->assertJsonPath('invoices', null)->assertJsonPath('can_manage_billing', false);
    $this->actingAs($w->clientOwnerA)->get($w->api($w->a, "billing/invoices/{$invoice->publicId()}/pdf"))->assertNotFound();
    $this->actingAs($w->clientOwnerA)->postJson($w->api($w->a, 'billing/plan-request'), ['plan_id' => 'tienda_crece'])->assertForbidden();
    expect(PlanChangeRequest::query()->count())->toBe(0);

    // La dueña de la agencia sí, desde cualquiera de sus clientes.
    $this->actingAs($w->owner)->getJson($w->api($w->b, 'billing'))->assertOk()
        ->assertJsonPath('can_manage_billing', true)->assertJsonCount(1, 'invoices');
});

it('la dueña de una cuenta directa sigue viendo sus facturas (D3)', function () {
    Storage::fake('local');
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $this->actingAs($owner)->getJson('/api/w/'.$ws->publicId().'/billing')->assertOk()->assertJsonPath('can_manage_billing', true);
});

it('un agente no ve la lista de personas de una automatización (D5)', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $agent = $this->addMember($ws, WorkspaceRole::Agent, twoFactor: true);
    $marketing = $this->addMember($ws, WorkspaceRole::Marketing, twoFactor: true);
    [$flow, $contact] = app(CurrentWorkspace::class)->run($ws, fn () => [
        Flow::query()->create(['workspace_id' => $ws->id, 'name' => 'Carrito', 'status' => 'active', 'trigger' => ['type' => 'manual'], 'holdout_pct' => 0]),
        Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']),
    ]);
    DB::table('flow_runs')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'flow_id' => $flow->id, 'flow_version_id' => strtoupper((string) Str::ulid()),
        'contact_id' => $contact->id, 'status' => 'waiting', 'is_holdout' => false, 'trigger_key' => 'event:'.Str::ulid(),
        'context' => '{}', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $url = '/api/w/'.$ws->publicId().'/flows/'.$flow->publicId().'/runs';

    $this->actingAs($agent)->getJson($url)->assertForbidden();
    $this->actingAs($marketing)->getJson($url)->assertOk()->assertJsonPath('data.0.contact.name', 'Ana');

    // Otro negocio no ve el flujo.
    $other = $this->userWith2fa();
    $this->workspaceFor($other, 'Otra');
    $this->actingAs($other)->getJson($url)->assertNotFound();
});

it('lo cobrado por las pasarelas no se le muestra a un agente (D7)', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $agent = $this->addMember($ws, WorkspaceRole::Agent, twoFactor: true);
    $url = '/api/w/'.$ws->publicId().'/payments/accounts';

    $this->actingAs($agent)->getJson($url)->assertOk()->assertJsonPath('data.stats', null);
    $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('data.stats.days', 30);
});

it('el diagnóstico del sitio es de quien administra los sitios (D7)', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $viewer = $this->addMember($ws, WorkspaceRole::Viewer, twoFactor: true);
    [$site] = $this->connectedSite($ws);

    $this->actingAs($viewer)->postJson('/api/w/'.$ws->publicId().'/sites/'.$site->publicId().'/commands/site.diagnostics')->assertForbidden();
});
