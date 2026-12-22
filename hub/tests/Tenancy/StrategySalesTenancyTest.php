<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «Ver los pedidos» de una estrategia (0.34.0, revisión de módulos A7, hub/CLAUDE.md §4): la hoja de un espacio de
 * trabajo nunca trae ventas de otro, aunque las dos estrategias se llamen igual y las fechas coincidan.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    foreach (['a' => 1, 'b' => 3] as $k => $n) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
        for ($i = 0; $i < $n; $i++) {
            $contact = app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']));
            DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'stage' => 'won', 'origin' => 'form',
                'value_ws' => 10000, 'won_at' => '2026-12-11 15:00:00', 'created_at' => '2026-12-10 15:00:00', 'updated_at' => '2026-12-11 15:00:00']);
        }
        // Encendida: una estrategia apagada no cuenta dinero (0.75.0).
        app(CurrentWorkspace::class)->run($ws, fn () => Flow::query()->create(['workspace_id' => $ws->id, 'name' => 'Responde rápido', 'template_key' => 'service_lead',
            'status' => 'active', 'trigger' => ['type' => 'manual']]));
        $this->{$k} = ['ws' => $ws, 'owner' => $owner];
    }
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('las ventas de una estrategia solo traen lo de su espacio de trabajo', function () {
    $sheet = fn (array $t, array $as) => $this->actingAs($as['owner'])
        ->getJson("/api/w/{$t['ws']->publicId()}/home/detail?metric=strategy_sales&period=month&strategy=service_lead");

    foreach (['a' => 1, 'b' => 3] as $k => $n) {
        $data = $sheet($this->{$k}, $this->{$k})->assertOk()->json();
        expect($data['total'])->toBe($n)
            ->and(collect($data['rows'])->sum(fn ($r) => (float) $r['amount']))->toEqual(10000.0 * $n);
    }
    // Con la sesión de un negocio no se abre el otro.
    $sheet($this->b, $this->a)->assertNotFound();
});
