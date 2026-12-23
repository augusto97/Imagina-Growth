<?php

use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Reports\Mail\WeeklyReportMail;
use App\Domain\Reports\SendWeeklyReport;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * Los informes por correo (0.84.0): la pantalla decía que cada dueño los apagaba «en sus avisos», pero ese interruptor no existía y
 * no había cómo dejar de recibirlos. Ahora está en Informes y cada quien cambia solo lo suyo.
 */

beforeEach(function () {
    Mail::fake();
    $this->owner = $this->userWith2fa(['email' => 'duena@panaderia.co'])->refresh();
    $this->ws = $this->workspaceFor($this->owner, 'Panadería');
    $this->partner = $this->userWith2fa(['email' => 'socio@panaderia.co'])->refresh();
    $this->ws->users()->attach($this->partner->id, ['role' => 'owner', 'notifications' => json_encode(['otra_cosa' => 1])]);
    $this->api = '/api/w/'.$this->ws->publicId().'/reports';
    $this->send = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => app(SendWeeklyReport::class)->handle($this->ws, null, true));
});

it('cada dueño apaga y prende en Informes los correos que le llegan', function () {
    $this->actingAs($this->owner)->getJson($this->api)->assertOk()
        ->assertJsonPath('emails', ['monthly' => true, 'weekly' => true])->assertJsonPath('recipients.weekly.count', 2);

    $this->putJson($this->api.'/email', ['report' => 'weekly', 'on' => false])->assertOk()
        ->assertJsonPath('emails', ['monthly' => true, 'weekly' => false])
        ->assertJsonPath('recipients.weekly.count', 1)->assertJsonPath('recipients.monthly.count', 2);
    ($this->send)();
    Mail::assertQueued(WeeklyReportMail::class, 1);
    Mail::assertQueued(WeeklyReportMail::class, fn ($m) => $m->hasTo('socio@panaderia.co'));

    // El otro dueño no cambió, y al suyo no se le borra lo demás que tenga guardado.
    $this->actingAs($this->partner)->putJson($this->api.'/email', ['report' => 'monthly', 'on' => false])->assertOk()->assertJsonPath('emails', ['monthly' => false, 'weekly' => true]);
    expect(json_decode((string) DB::table('workspace_user')->where('user_id', $this->partner->id)->value('notifications'), true))->toEqual(['otra_cosa' => 1, 'monthly_report' => false])
        ->and(MonthlyReports::recipients($this->ws)->pluck('email')->all())->toBe(['duena@panaderia.co']);

    $this->actingAs($this->owner)->putJson($this->api.'/email', ['report' => 'weekly', 'on' => true])->assertOk()->assertJsonPath('recipients.weekly.count', 2);
});

it('a quien no le llegan no se le ofrece apagarlos', function () {
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->getJson($this->api)->assertOk()->assertJsonPath('emails', null);
    $this->putJson($this->api.'/email', ['report' => 'weekly', 'on' => false])->assertForbidden();

    // Sin dueño les llegan a los administradores: entonces sí eligen.
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $this->actingAs($admin)->getJson($this->api)->assertOk()->assertJsonPath('emails', null);
    DB::table('workspace_user')->where('workspace_id', $this->ws->id)->where('role', 'owner')->delete();
    $this->getJson($this->api)->assertOk()->assertJsonPath('emails', ['monthly' => true, 'weekly' => true]);
    $this->putJson($this->api.'/email', ['report' => 'monthly', 'on' => false])->assertOk()->assertJsonPath('recipients.monthly.count', 0);
    $this->putJson($this->api.'/email', ['report' => 'diario', 'on' => false])->assertUnprocessable();
});
