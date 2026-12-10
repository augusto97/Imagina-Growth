<?php

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Workspaces\Support\TeamSeats;
use Illuminate\Support\Facades\DB;

/*
 * Plan de entrada «Conversaciones» (estrategia.md §6, A1 de la revisión de 2026-12): WhatsApp, bandeja con el equipo,
 * agente con IA, clientes (personas, leads y agenda) y el resumen de lo que vendió.
 */

function conversacionesMigration(): object
{
    return require database_path('migrations/2026_12_21_400100_add_conversaciones_plan.php');
}

beforeEach(function () {
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
});

it('el plan trae lo de conversar y vender, y nada de lo que llega con los planes de crecimiento', function () {
    $plan = Plan::query()->findOrFail('conversaciones');

    expect($plan->name)->toBe('Conversaciones')
        ->and($plan->metric)->toBe('contacts')
        ->and($plan->public)->toBeTrue()
        ->and($plan->modules)->toEqualCanonicalizing(['inbox', 'ai', 'ai_agent', 'services', 'bookings'])
        ->and($plan->limits['users'])->toBe(5)
        ->and($plan->limits['emails'])->toBe(0)
        ->and($plan->limits['ai_agents'])->toBe(0);
});

it('un negocio con el plan atiende, usa el agente, los leads y la agenda, pero no fidelización ni herramientas del sitio', function () {
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'conversaciones']);
    app(PlanResolver::class)->refresh($this->ws);
    $e = app(Entitlements::class);

    foreach (['inbox', 'ai', 'ai_agent', 'services', 'bookings'] as $module) {
        expect($e->allows($this->ws, $module))->toBeTrue("debería tener {$module}");
    }
    foreach (['onsite', 'loyalty', 'referrals', 'reviews', 'quotes', 'api', 'mcp', 'agency_reports', 'white_label'] as $module) {
        expect($e->allows($this->ws, $module))->toBeFalse("no debería tener {$module}");
    }
    expect($e->limit($this->ws, 'users'))->toBe(5)
        ->and(app(TeamSeats::class)->summary($this->ws))->toBe(['used' => 1, 'limit' => 5]);
});

it('la migración lo crea en las instalaciones que no lo tienen', function () {
    Plan::query()->whereKey('conversaciones')->delete();

    conversacionesMigration()->up();

    expect(Plan::query()->find('conversaciones')?->modules)->toContain('ai_agent');
});

it('la migración no pisa un plan «conversaciones» que el administrador ya editó ni toca los demás', function () {
    Plan::query()->whereKey('conversaciones')->update(['name' => 'Chats + IA', 'price_usd' => '79']);
    Plan::query()->whereKey('tienda_inicio')->update(['name' => 'Tienda · Arranque']);

    conversacionesMigration()->up();
    PlanCatalog::ensure('conversaciones');

    expect(Plan::query()->find('conversaciones')->name)->toBe('Chats + IA')
        ->and((float) Plan::query()->find('conversaciones')->price_usd)->toBe(79.0)
        ->and(Plan::query()->find('tienda_inicio')->name)->toBe('Tienda · Arranque')
        ->and(Plan::query()->count())->toBe(count(config('igr-plans.plans')));
});

it('a un negocio de servicios sin bandeja le sugiere «Conversaciones», el plan más barato que la trae', function () {
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'servicios_inicio']);
    app(PlanResolver::class)->refresh($this->ws);

    $me = $this->actingAs($this->owner->fresh())->getJson('/api/me')->assertOk()->json('workspaces');
    $ws = collect($me)->firstWhere('id', $this->ws->publicId());

    expect($ws['upgrade_plans'])->toMatchArray(['inbox' => 'Conversaciones', 'ai_agent' => 'Conversaciones'])
        ->and($ws['upgrade_plans'])->not->toHaveKey('quotes');
});
