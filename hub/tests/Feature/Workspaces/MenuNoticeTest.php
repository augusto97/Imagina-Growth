<?php

use App\Domain\Workspaces\Support\MenuNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * El aviso de que el menú cambió (0.20.0, docs/diseno/enfoque-v3.md §3): una sola vez por persona y solo para quien usó
 * el menú de antes de la 0.15.0. Quien llega después, o termina la bienvenida, no lo ve nunca.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'UTC'));
});

it('le sale a quien usó la app antes de la 0.15.0, una sola vez y en todos sus espacios', function () {
    $user = $this->userWith2fa(['created_at' => CarbonImmutable::parse(MenuNotice::SINCE)->subMonth()]);
    $this->workspaceFor($user, 'Pinturas La 14');
    $this->workspaceFor($user, 'Pinturas La 15');

    expect($this->actingAs($user->fresh())->getJson('/api/me')->assertOk()->json('user.menu_notice'))->toBeTrue();

    $this->actingAs($user->fresh())->postJson('/api/me/menu-notice')->assertOk()->assertJson(['menu_notice' => false]);
    expect($this->actingAs($user->fresh())->getJson('/api/me')->json('user.menu_notice'))->toBeFalse()
        ->and(DB::table('users')->where('id', $user->id)->value('menu_notice_seen_at'))->not->toBeNull();

    // Cerrarlo otra vez no cambia la fecha en que lo cerró.
    $first = DB::table('users')->where('id', $user->id)->value('menu_notice_seen_at');
    $this->travel(1)->days();
    $this->actingAs($user->fresh())->postJson('/api/me/menu-notice')->assertOk();
    expect(DB::table('users')->where('id', $user->id)->value('menu_notice_seen_at'))->toBe($first);
});

it('no le sale a quien llegó con el menú nuevo', function () {
    $user = $this->userWith2fa(['created_at' => CarbonImmutable::parse(MenuNotice::SINCE)->addMinute()]);
    $this->workspaceFor($user);

    expect($this->actingAs($user->fresh())->getJson('/api/me')->json('user.menu_notice'))->toBeFalse();
});

it('terminar la bienvenida lo da por visto', function () {
    $user = $this->userWith2fa(['created_at' => CarbonImmutable::parse(MenuNotice::SINCE)->subDay()]);
    $ws = $this->workspaceFor($user);
    expect($this->actingAs($user->fresh())->getJson('/api/me')->json('user.menu_notice'))->toBeTrue();

    $this->actingAs($user->fresh())->putJson("/api/w/{$ws->publicId()}/onboarding", ['welcome_seen' => true])->assertOk();
    expect($this->actingAs($user->fresh())->getJson('/api/me')->json('user.menu_notice'))->toBeFalse();
});

it('hay que haber iniciado sesión para cerrarlo', function () {
    $this->postJson('/api/me/menu-notice')->assertUnauthorized();
});
