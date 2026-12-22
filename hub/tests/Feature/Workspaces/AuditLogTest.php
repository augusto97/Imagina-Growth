<?php

use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Http\Controllers\Spa\AuditLogController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

/*
 * Registro de actividad legible (0.31.0, A8): cada entrada dice qué pasó en palabras, quién lo hizo (la persona, «La
 * IA», «Soporte de la agencia» o «Automático») y qué cambió, antes → después; se filtra por persona, tipo y fechas,
 * pagina por cursor y se descarga en CSV (dueño o administrador, queda en el registro y sin datos personales).
 */

beforeEach(function () {
    Mail::fake();
    $this->owner = $this->userWith2fa(['name' => 'Laura Dueña']);
    $this->ws = $this->workspaceFor($this->owner);
    $this->url = "/api/w/{$this->ws->publicId()}/audit-logs";
});

/** Una entrada directa del registro, con fecha. */
function agnAudit(Workspace $ws, string $action, array $changes = [], ?string $userId = null, ?string $at = null): int
{
    app(RecordAuditLog::class)->handle($action, null, $changes, $ws->id, $ws->account_id, $userId);
    $id = (int) DB::table('audit_logs')->where('workspace_id', $ws->id)->max('id');
    if ($at !== null) {
        DB::table('audit_logs')->where('id', $id)->update(['created_at' => $at]);
    }

    return $id;
}

/** @return array<string, mixed> la entrada de una acción en la respuesta */
function agnEntry(array $data, string $action): array
{
    $row = collect($data)->firstWhere('action', $action);
    expect($row)->not->toBeNull("No está {$action}");

    return $row;
}

it('dice cada cambio en palabras, quién lo hizo y antes → después', function () {
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}", ['name' => 'Pinturas La 15', 'currency' => 'USD'])->assertOk();
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}/members/{$agent->publicId()}", ['role' => 'admin'])->assertOk();

    $res = $this->actingAs($this->owner)->getJson($this->url)->assertOk();
    $updated = agnEntry($res->json('data'), 'workspace.updated');
    expect($updated['label'])->toBe('Cambió los datos del negocio')
        ->and($updated['group'])->toBe('settings')
        ->and($updated['group_label'])->toBe('Configuración')
        ->and($updated['actor'])->toBe(['kind' => 'user', 'id' => $this->owner->publicId(), 'name' => 'Laura Dueña'])
        ->and(collect($updated['changes'])->keyBy('field')->map(fn ($c) => [$c['label'], $c['before'], $c['after']])->all())
        ->toMatchArray(['business_name' => ['Nombre del negocio', 'Pinturas La 14', 'Pinturas La 15'], 'currency' => ['Moneda', 'COP', 'USD']]);

    $role = agnEntry($res->json('data'), 'member.role_changed');
    expect($role['label'])->toBe('Cambió el rol de alguien del equipo')
        ->and($role['group'])->toBe('team')
        ->and($role['changes'])->toBe([['field' => 'to', 'label' => 'Rol', 'before' => 'Agente', 'after' => 'Administrador']]);

    // Los IDs internos no se muestran.
    expect(json_encode($res->json('data')))->not->toContain($this->ws->id)->not->toContain($agent->id);
});

it('muestra el nombre del propio negocio al crearlo, y no uno tapado en las entradas viejas (0.81.0)', function () {
    $created = agnEntry($this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('data'), 'workspace.created');
    expect($created['details'])->toBe([['label' => 'Nombre del negocio', 'value' => (string) $this->ws->name]]);

    DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'workspace.created')->update(['changes' => json_encode(['name' => 'P********'])]);
    $old = agnEntry($this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('data'), 'workspace.created');
    expect($old['details'])->toBe([]);
    // El nombre de una persona sigue tapado.
    agnAudit($this->ws, 'member.invited', ['name' => 'Laura Gómez']);
    expect((string) DB::table('audit_logs')->where('action', 'member.invited')->value('changes'))->not->toContain('Gómez');
});

it('de los ajustes guardados como datos muestra solo lo que cambió', function () {
    // Un horario por día (0.34.0, A11): solo el día que cambió, con su nombre.
    $week = ['mon' => '08:00-17:00', 'tue' => '08:00-17:00', 'wed' => '08:00-17:00', 'thu' => null, 'fri' => null, 'sat' => '09:00-13:00', 'sun' => null, 'closed_holidays' => true];
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}", ['business_hours' => $week])->assertOk();
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}", ['business_hours' => ['sat' => null] + $week])->assertOk();

    $data = $this->actingAs($this->owner)->getJson($this->url.'?type=settings')->assertOk()->json('data');
    expect($data[0]['action'])->toBe('workspace.updated')
        ->and($data[0]['changes'])->toBe([['field' => 'settings.business_hours.sat', 'label' => 'Horario de atención › Sábado', 'before' => '09:00-13:00', 'after' => '—']]);
});

it('dice en palabras los valores propios de un campo, nunca la clave técnica (0.59.0)', function () {
    agnAudit($this->ws, 'workspace.vertical_defaults_applied', ['vertical' => 'health', 'pipeline' => 'created', 'industry' => 'unchanged']);
    agnAudit($this->ws, 'workspace.updated', ['before' => ['business_type' => 'store'], 'after' => ['business_type' => 'services']]);

    $data = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('data');
    $applied = agnEntry($data, 'workspace.vertical_defaults_applied');
    expect(collect($applied['details'])->pluck('value', 'label')->all())
        ->toBe(['Actividad' => 'Salud y bienestar', 'Embudo' => 'Creado', 'Industria' => 'Sin cambios']);
    expect(agnEntry($data, 'workspace.updated')['changes'])
        ->toBe([['field' => 'business_type', 'label' => 'Tipo de negocio', 'before' => 'Tienda online', 'after' => 'Servicios']]);
});

it('reconoce a la IA, lo automático y quien ya no está', function () {
    agnAudit($this->ws, 'agent.procedure_created', ['origin' => 'ai', 'name' => 'Cambios y devoluciones']);
    agnAudit($this->ws, 'agent.profiles_paused_by_plan', ['count' => 3]);
    agnAudit($this->ws, 'flow.published', ['version' => 2], (string) Str::ulid());

    $data = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('data');
    expect(agnEntry($data, 'agent.procedure_created')['actor'])->toBe(['kind' => 'ai', 'id' => null, 'name' => 'La IA'])
        ->and(agnEntry($data, 'agent.profiles_paused_by_plan')['actor'])->toBe(['kind' => 'system', 'id' => null, 'name' => 'Automático'])
        ->and(agnEntry($data, 'agent.profiles_paused_by_plan')['details'])->toBe([['label' => 'Cantidad', 'value' => '3']])
        ->and(agnEntry($data, 'flow.published')['actor']['name'])->toBe('Alguien que ya no está')
        ->and(agnEntry($data, 'flow.published')['details'])->toBe([['label' => 'Versión', 'value' => '2']]);
});

it('dice «Soporte de la agencia» con el nombre de quien entró sin ser del equipo', function () {
    $w = AgencyWorld::make($this);
    $this->actingAs($w->member)->getJson($w->api($w->a))->assertOk();
    $this->actingAs($w->member)->patchJson($w->api($w->a), ['name' => 'Cliente A editado'])->assertOk();

    $res = $this->actingAs($w->clientOwnerA)->getJson($w->api($w->a, 'audit-logs'))->assertOk();
    $support = agnEntry($res->json('data'), 'support.entered');
    $edit = agnEntry($res->json('data'), 'workspace.updated');
    expect($support['actor']['kind'])->toBe('agency_support')
        ->and($support['actor']['name'])->toBe('Soporte de la agencia (Beto Agencia)')
        ->and($edit['actor']['kind'])->toBe('agency_support')
        ->and($edit['actor']['name'])->toBe('Soporte de la agencia (Beto Agencia)');

    // En el filtro de personas aparece como soporte, y el tipo «Soporte de la agencia» trae lo que hizo.
    $person = collect($res->json('meta.people'))->firstWhere('id', $w->member->publicId());
    expect($person['kind'])->toBe('agency_support');
    $byType = $this->actingAs($w->clientOwnerA)->getJson($w->api($w->a, 'audit-logs?type=agency_support'))->assertOk()->json('data');
    expect(collect($byType)->pluck('action')->all())->toContain('support.entered', 'workspace.updated')
        ->and(collect($byType)->pluck('actor.kind')->unique()->values()->all())->toBe(['agency_support']);
});

it('filtra por persona, por tipo y por fechas en la zona del negocio', function () {
    $this->ws->forceFill(['timezone' => 'America/Bogota'])->save();
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    agnAudit($this->ws, 'flow.published', [], $admin->id, '2026-12-01 15:00:00');
    agnAudit($this->ws, 'member.invited', ['role' => 'agent'], $this->owner->id, '2026-12-02 15:00:00');
    agnAudit($this->ws, 'agent.procedure_created', ['origin' => 'ai'], null, '2026-12-03 04:30:00'); // 2 dic. 23:30 en Bogotá
    agnAudit($this->ws, 'contacts.exported', ['count' => 10], $this->owner->id, '2026-12-04 15:00:00');

    $get = fn (string $q) => collect($this->actingAs($this->owner)->getJson($this->url.'?'.$q)->assertOk()->json('data'))->pluck('action')->all();

    expect($get('user='.$admin->publicId()))->toBe(['flow.published'])
        ->and($get('user=ai'))->toBe(['agent.procedure_created'])
        ->and($get('user=system'))->not->toContain('agent.procedure_created', 'flow.published')
        ->and($get('type=team'))->toBe(['member.invited'])
        ->and($get('type=exports_deletions'))->toBe(['contacts.exported'])
        ->and($get('type=marketing'))->toBe(['flow.published'])
        ->and($get('from=2026-12-02&to=2026-12-02'))->toBe(['agent.procedure_created', 'member.invited'])
        ->and($get('user='.$this->owner->publicId().'&from=2026-12-03&to=2026-12-10'))->toBe(['contacts.exported']);

    $this->actingAs($this->owner)->getJson($this->url.'?type=nada')->assertStatus(422);
    $this->actingAs($this->owner)->getJson($this->url.'?from=2026-12-05&to=2026-12-01')->assertStatus(422);
    $this->actingAs($this->owner)->getJson($this->url.'?user=usr_noexiste')->assertOk()->assertJsonPath('data', []);
});

it('pagina por cursor sin repetir ni saltarse entradas', function () {
    DB::table('audit_logs')->where('workspace_id', $this->ws->id)->delete();
    $rows = [];
    for ($i = 0; $i < AuditLogController::PER_PAGE + 7; $i++) {
        $rows[] = ['workspace_id' => $this->ws->id, 'account_id' => $this->ws->account_id, 'user_id' => $this->owner->id,
            'action' => 'flow.published', 'changes' => json_encode(['version' => $i]), 'created_at' => now()->subMinutes($i)];
    }
    DB::table('audit_logs')->insert($rows);

    $first = $this->actingAs($this->owner)->getJson($this->url)->assertOk();
    expect($first->json('data'))->toHaveCount(AuditLogController::PER_PAGE)
        ->and($first->json('next_cursor'))->not->toBeNull();
    $second = $this->actingAs($this->owner)->getJson($this->url.'?cursor='.$first->json('next_cursor'))->assertOk();
    expect($second->json('data'))->toHaveCount(7)->and($second->json('next_cursor'))->toBeNull();

    $ids = [...collect($first->json('data'))->pluck('id'), ...collect($second->json('data'))->pluck('id')];
    expect(array_unique($ids))->toHaveCount(AuditLogController::PER_PAGE + 7);
});

it('solo el dueño y el administrador ven el registro y lo descargan', function () {
    foreach ([WorkspaceRole::Marketing, WorkspaceRole::Agent, WorkspaceRole::Viewer] as $role) {
        $user = $this->addMember($this->ws, $role);
        $this->actingAs($user)->getJson($this->url)->assertForbidden();
        $this->actingAs($user)->get($this->url.'/export')->assertForbidden();
    }
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $this->actingAs($admin)->getJson($this->url)->assertOk()->assertJsonPath('meta.can_export', true);
    $this->actingAs($admin)->get($this->url.'/export')->assertOk();
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'audit.exported')->count())->toBe(1);
});

it('el CSV dice todo en palabras, queda en el registro y no lleva datos personales ni IDs', function () {
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/invitations", ['email' => 'pedro.perez@cafe.co', 'role' => 'agent'])->assertCreated();
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}", ['name' => 'Pinturas La 15'])->assertOk();

    $res = $this->actingAs($this->owner)->get($this->url.'/export?type=team');
    $res->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    expect($res->headers->get('content-disposition'))->toContain('registro-de-actividad-');
    $csv = $res->streamedContent();

    expect($csv)->toStartWith("\xEF\xBB\xBF".'"Fecha y hora",Quién,Tipo,"Qué hizo","Qué cambió",Detalles')
        ->toContain('Laura Dueña')
        ->toContain('Invitó a alguien al equipo')
        ->toContain('Agente')
        ->not->toContain('pedro.perez@cafe.co')
        ->not->toContain('Cambió los datos del negocio') // filtrado por tipo
        ->not->toContain($this->owner->id)
        ->not->toContain($this->owner->publicId())
        ->not->toContain($this->ws->id);

    $log = DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'audit.exported')->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($this->owner->id)
        ->and(json_decode((string) $log->changes, true))->toBe(['count' => 1, 'filters' => ['type']]);
});

it('ve solo el registro de su espacio de trabajo', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra tienda');
    agnAudit($other, 'flow.published', ['version' => 9]);

    $data = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('data');
    expect(collect($data)->pluck('action')->all())->not->toContain('flow.published');
});
