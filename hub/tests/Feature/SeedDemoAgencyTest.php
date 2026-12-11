<?php

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Demo\DemoAgencySeeder;
use Illuminate\Support\Facades\DB;

/*
 * Demo de agencia (0.34.0, revisión de módulos A14, modulos.md M22): `igr:seed-demo --agencia` crea la cuenta de
 * agencia con su dueño, su propio negocio y tres clientes, sin duplicar nada al repetirse.
 */

it('crea la agencia con su negocio y tres clientes que se ven como soporte', function () {
    $this->artisan('igr:seed-demo', ['--agencia' => true])
        ->expectsOutputToContain(DemoAgencySeeder::EMAIL)
        ->expectsOutputToContain('lista con 3 clientes')
        ->assertSuccessful();

    $user = User::query()->where('email', DemoAgencySeeder::EMAIL)->sole();
    $account = DB::table('accounts')->where('name', DemoAgencySeeder::ACCOUNT)->sole();
    expect($account->type)->toBe('agency')
        ->and($account->plan_id)->toBe(DemoAgencySeeder::PLAN)
        ->and(DB::table('account_user')->where('account_id', $account->id)->where('user_id', $user->id)->value('role'))->toBe('agency_owner');

    $workspaces = Workspace::query()->where('account_id', $account->id)->get()->keyBy('name');
    expect($workspaces->keys()->sort()->values()->all())->toBe(collect(DemoAgencySeeder::CLIENTS)->pluck('name')->push(DemoAgencySeeder::ACCOUNT)->sort()->values()->all());

    $own = $workspaces[DemoAgencySeeder::ACCOUNT];
    $dental = $workspaces['Consultorio Dental Sonrisa'];
    expect(DB::table('workspace_user')->where('workspace_id', $own->id)->where('user_id', $user->id)->value('role'))->toBe('owner')
        ->and(DB::table('workspace_user')->whereIn('workspace_id', $workspaces->reject(fn (Workspace $w) => $w->name === DemoAgencySeeder::ACCOUNT)->pluck('id'))->count())->toBe(0)
        ->and($dental->country)->toBe('MX')->and($dental->currency)->toBe('MXN')->and($dental->locale)->toBe('es-MX');

    // Su negocio es suyo; a los clientes entra como soporte (la franja de la 0.34.0) y desde todos ve el panel.
    $me = collect($this->actingAs($user->fresh() ?? $user)->getJson('/api/me')->assertOk()->json('workspaces'))->keyBy('name');
    expect($me[DemoAgencySeeder::ACCOUNT]['support'])->toBeFalse()
        ->and($me['Café La Montaña']['support'])->toBeTrue()
        ->and($me['Repuestos El Llano']['support'])->toBeTrue()
        ->and($me[DemoAgencySeeder::ACCOUNT]['abilities'])->toContain('viewAgency');
});

it('repetirla no duplica la cuenta, los negocios ni a la persona', function () {
    $this->artisan('igr:seed-demo', ['--agencia' => true])->assertSuccessful();
    $this->artisan('igr:seed-demo', ['--agencia' => true])->expectsOutputToContain('ya estaba lista')->assertSuccessful();

    $account = DB::table('accounts')->where('name', DemoAgencySeeder::ACCOUNT)->sole();
    expect(DB::table('users')->where('email', DemoAgencySeeder::EMAIL)->count())->toBe(1)
        ->and(Workspace::query()->where('account_id', $account->id)->count())->toBe(4)
        ->and(DB::table('account_user')->where('account_id', $account->id)->count())->toBe(1);
});

it('no corre en producción', function () {
    app()->detectEnvironment(fn () => 'production');
    $this->artisan('igr:seed-demo', ['--agencia' => true])->assertFailed();
    expect(DB::table('accounts')->where('name', DemoAgencySeeder::ACCOUNT)->exists())->toBeFalse();
});
