<?php

use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Support\Storefront;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/LoyaltyFixtures.php';

/*
 * El programa de puntos visible en la tienda (0.30.0, revisión de módulos W6, modulos.md M13): el botón flotante de
 * recompensas se guarda en `loyalty_programs.storefront` y llega en `rewards` de widgets.json solo con el programa
 * activo y el botón encendido. El panel dice qué sitios tienen un plugin que aún no lo muestra.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->base = "/api/w/{$this->ws->publicId()}/loyalty";
    $this->widgets = "/p/{$this->site->public_key}/widgets.json?page_type=home&path=/";
});

it('el botón de recompensas empieza apagado a la izquierda y solo marketing lo cambia', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);

    $res = $this->actingAs($viewer)->getJson($this->base)->assertOk();
    expect($res->json('storefront'))->toBe(['launcher' => false, 'position' => 'left'])
        ->and($res->json('plugin.version'))->toBe(PluginRelease::STORE_WIDGETS_V2)
        ->and($res->json('plugin.old_sites'))->toBeArray();

    $this->actingAs($viewer)->putJson("{$this->base}/storefront", ['launcher' => true, 'position' => 'right'])->assertForbidden();
    $this->actingAs($marketing)->putJson("{$this->base}/storefront", ['launcher' => true, 'position' => 'centro'])
        ->assertStatus(422)->assertJsonValidationErrors('position');
    $this->actingAs($marketing)->putJson("{$this->base}/storefront", ['position' => 'right'])
        ->assertStatus(422)->assertJsonValidationErrors('launcher');

    $res = $this->actingAs($marketing)->putJson("{$this->base}/storefront", ['launcher' => true, 'position' => 'right'])->assertOk();
    expect($res->json('storefront'))->toBe(['launcher' => true, 'position' => 'right'])
        // Sin programa, guardar el botón lo crea en borrador: no se activa solo.
        ->and($res->json('program.status'))->toBe('draft');
    expect(DB::table('audit_logs')->where('action', 'loyalty.storefront_saved')->count())->toBe(1);
});

it('widgets.json trae el botón solo con el programa activo y el botón encendido', function () {
    expect($this->getJson($this->widgets)->assertOk()->json())->not->toHaveKey('rewards');

    // Botón encendido con el programa en borrador: nada.
    $this->actingAs($this->owner)->putJson("{$this->base}/storefront", ['launcher' => true, 'position' => 'left'])->assertOk();
    expect($this->getJson($this->widgets)->json())->not->toHaveKey('rewards');

    // Al activar el programa, guardar renueva la caché y sale el botón con el nombre de los puntos.
    $this->actingAs($this->owner)->putJson("{$this->base}/program", loyaltyStorefrontProgram())->assertOk();
    expect($this->getJson($this->widgets)->json('rewards'))->toBe(['position' => 'left', 'label' => 'Mis recompensas', 'currency_name' => 'Puntos Pintor']);

    // Cambiarlo de lado o apagarlo también renueva la caché.
    $this->actingAs($this->owner)->putJson("{$this->base}/storefront", ['launcher' => true, 'position' => 'right'])->assertOk();
    expect($this->getJson($this->widgets)->json('rewards.position'))->toBe('right');
    $this->actingAs($this->owner)->putJson("{$this->base}/storefront", ['launcher' => false, 'position' => 'right'])->assertOk();
    expect($this->getJson($this->widgets)->json())->not->toHaveKey('rewards');
});

it('un valor guardado a mano que no se entiende vuelve a lo de fábrica', function () {
    $program = loyaltyProgram($this->ws, ['storefront' => ['launcher' => 'sí', 'position' => 'arriba']]);
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => Storefront::of(LoyaltyProgram::query()->find($program->id))))
        ->toBe(['launcher' => true, 'position' => 'left']);
});

/** @return array<string, mixed> */
function loyaltyStorefrontProgram(): array
{
    return [
        'status' => 'active', 'currency_name' => 'Puntos Pintor', 'pending_days' => 15,
        'earn_rules' => ['per_amount' => ['points' => 1, 'amount' => '1000'], 'basis' => 'without_shipping', 'signup' => 100, 'birthday' => 0, 'review' => 0, 'review_media' => 0, 'profile' => 0, 'category_multipliers' => [], 'campaigns' => []],
        'redeem_rules' => ['min_points' => 0, 'coupon_expiry_days' => 30],
        'expiry_policy' => ['months' => 12, 'warning_days' => 15],
        'wallet_rules' => ['cashback_pct' => 0],
    ];
}
