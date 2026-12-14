<?php

use App\Domain\Consent\Support\DeferralLog;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Reglas de envío a la vista y ajustables (0.34.0, revisión de módulos M10; cumplimiento.md §4 a §7): el horario legal
 * de cada país con contactos, los próximos festivos, los límites de frecuencia (solo dentro de lo que permite la ley) y
 * lo aplazado esta semana con su motivo. Todas las pruebas fijan la fecha: ninguna depende de la hora en que corre.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    // Domingo 13 de diciembre de 2026, 10:00 en Bogotá: no se envía marketing.
    $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00:00', 'America/Bogota'));
});

function sendingRules($test, $user = null): array
{
    return $test->actingAs($user ?? $test->owner)->getJson("/api/w/{$test->ws->publicId()}/consent/sending-rules")->assertOk()->json();
}

function srSend($test, MessageKind $kind = MessageKind::Marketing, bool $isTest = false, ?string $to = null): DispatchResult
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $test->ws->id, $test->contact->id, Channel::WhatsApp, $kind, 'flow', sourceId: 'fl_01', templateId: 'tpl_wa', isTest: $isTest, to: $to,
    )));
}

it('muestra el horario legal de Colombia, que hoy domingo no se envía y cuándo vuelve, y los próximos festivos', function () {
    $rules = sendingRules($this);
    $co = $rules['countries'][0];
    expect($rules['country'])->toBe('CO')->and($rules['timezone'])->toBe('America/Bogota')
        ->and($co)->toMatchArray(['country' => 'CO', 'own_rules' => true, 'open_now' => false, 'closed_reason' => 'sunday'])
        ->and($co['days'][0])->toBe(['day' => 1, 'from' => '07:00', 'to' => '19:00'])
        ->and($co['days'][5])->toBe(['day' => 6, 'from' => '08:00', 'to' => '15:00'])
        ->and($co['days'][6])->toBe(['day' => 7, 'from' => null, 'to' => null])
        ->and(CarbonImmutable::parse($co['next_open'])->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-12-14 07:00')
        ->and(array_column($co['holidays'], 'date'))->toContain('2026-12-25', '2027-01-01', '2027-01-11')
        ->and(array_column($co['holidays'], 'date'))->not->toContain('2026-12-08');
});

it('suma los países de sus contactos: México con su horario y los demás con el estándar de Colombia', function () {
    app(CurrentWorkspace::class)->run($this->ws, function () {
        Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Lupe', 'country' => 'MX']);
        Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Sofi', 'country' => 'AR']);
    });
    $countries = collect(sendingRules($this)['countries'])->keyBy('country');
    expect($countries->keys()->all())->toBe(['CO', 'AR', 'MX'])
        ->and($countries['MX'])->toMatchArray(['own_rules' => true, 'contacts' => 1, 'timezone' => 'America/Mexico_City'])
        ->and($countries['MX']['days'][5])->toBe(['day' => 6, 'from' => '09:00', 'to' => '20:00'])
        ->and($countries['AR'])->toMatchArray(['own_rules' => false])
        ->and($countries['AR']['days'][0])->toBe(['day' => 1, 'from' => '07:00', 'to' => '19:00']);
});

it('los límites se ajustan solo dentro de la ley, quedan en la configuración que usa el envío y en el registro', function () {
    expect(sendingRules($this)['frequency'])->toBe(['per_day' => 1, 'per_week' => 3, 'one_channel_per_week' => false, 'max_per_week' => 6, 'default_per_week' => 3, 'skip_complaints' => true, 'pause_active_chat' => true]);
    $api = "/api/w/{$this->ws->publicId()}/consent/sending-rules";

    $res = $this->actingAs($this->owner)->putJson($api, ['marketing_per_week' => 2, 'one_channel_per_week' => true])->assertOk()->json();
    expect($res['frequency'])->toMatchArray(['per_day' => 1, 'per_week' => 2, 'one_channel_per_week' => true])
        ->and($this->ws->fresh()->setting('frequency'))->toMatchArray(['marketing_per_day' => 1, 'marketing_per_week' => 2, 'one_channel_per_week' => true]);
    $log = DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'workspace.sending_rules_updated')->first();
    expect($log)->not->toBeNull()
        ->and(json_decode((string) $log->changes, true))->toBe(['before' => ['marketing_per_week' => 3, 'one_channel_per_week' => false, 'skip_complaints' => true, 'pause_active_chat' => true], 'after' => ['marketing_per_week' => 2, 'one_channel_per_week' => true, 'skip_complaints' => true, 'pause_active_chat' => true]]);

    // Más de seis por semana no: uno al día y nunca el domingo. Ni cero.
    $this->actingAs($this->owner)->putJson($api, ['marketing_per_week' => 7])->assertUnprocessable()->assertJsonPath('errors.marketing_per_week.0', fn (string $m) => str_contains($m, 'uno al día'));
    $this->actingAs($this->owner)->putJson($api, ['marketing_per_week' => 0])->assertUnprocessable();
    // Lo mismo no deja otra línea en el registro.
    $this->actingAs($this->owner)->putJson($api, ['marketing_per_week' => 2])->assertOk();
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'workspace.sending_rules_updated')->count())->toBe(1);

    // Quien solo ve, lo ve pero no lo cambia; un agente de la bandeja tampoco.
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    expect(sendingRules($this, $viewer)['frequency']['per_week'])->toBe(2);
    $this->actingAs($viewer)->putJson($api, ['marketing_per_week' => 5])->assertForbidden();
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->putJson($api, ['marketing_per_week' => 5])->assertForbidden();
});

it('el límite semanal ajustado es el que usa el envío', function () {
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/consent/sending-rules", ['marketing_per_week' => 1])->assertOk();
    $this->ws->refresh();
    // Lunes: sale el primero; el martes, el segundo se aplaza por el tope semanal hasta el lunes siguiente.
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'America/Bogota'));
    expect(srSend($this)->status)->toBe(DispatchResult::QUEUED);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'America/Bogota'));
    $second = srSend($this);
    expect($second->status)->toBe(DispatchResult::DEFERRED)->and($second->reason)->toBe('frequency_week');
});

it('cuenta lo aplazado esta semana por motivo: el horario, el tope; no las pruebas ni lo transaccional', function () {
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
    // Domingo: se aplaza (la semana local empezó el lunes 7).
    expect(srSend($this)->reason)->toBe('sunday');
    expect(srSend($this, MessageKind::Utility)->status)->toBe(DispatchResult::QUEUED);
    srSend($this, isTest: true, to: '+573009998877');
    // Un aplazamiento de la semana pasada no suma en esta.
    $this->travelTo(CarbonImmutable::parse('2026-12-05 21:00:00', 'America/Bogota'));
    expect(srSend($this)->reason)->toBe('outside_hours');
    $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00:00', 'America/Bogota'));

    $week = sendingRules($this)['week'];
    expect($week)->toMatchArray(['from' => '2026-12-07', 'to' => '2026-12-13', 'total' => 1, 'last_week_total' => 1])
        ->and($week['reasons'])->toBe([['reason' => 'sunday', 'n' => 1]]);

    // Lo que no es de la política (programado para después) no cuenta.
    DeferralLog::record($this->ws, 'not_before');
    expect(sendingRules($this)['week']['total'])->toBe(1);
});

it('dice lo que espera ahora para salir y cuándo es lo primero', function () {
    DB::table('messages')->insert(['id' => '01JWAITMSG0000000000000001', 'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id,
        'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'flow', 'status' => 'deferred', 'policy_reason' => 'sunday',
        'deferred_until' => '2026-12-14 12:00:00', 'created_at' => now(), 'updated_at' => now()]);
    $waiting = sendingRules($this)['waiting'];
    expect($waiting)->toMatchArray(['total' => 1, 'messages' => 1, 'campaigns' => 0, 'flows' => 0])
        ->and(CarbonImmutable::parse($waiting['next_at'])->utc()->format('Y-m-d H:i'))->toBe('2026-12-14 12:00');
});
