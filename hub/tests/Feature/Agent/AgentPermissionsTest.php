<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Agent\Support\TeamApprovalFixtures;

require_once __DIR__.'/../Bookings/BookingFixtures.php';

/*
 * Un permiso por cada cosa que hace el agente (0.90.0, docs/diseno/conexiones-abiertas.md §5): la lista de lo que ya sabía hacer con lo
 * que hace hoy cada una, y el cambio, que vale en el momento, no toca lo demás y no deja dos pantallas diciendo cosas distintas.
 */
uses(TeamApprovalFixtures::class);

const PERM_COUPON = ['enabled' => true, 'coupon_code' => 'BIENVENIDA10', 'description' => '10 % en tu primera compra', 'min_subtotal' => '100000'];
const PERM_CHARGES = ['enabled' => true, 'currency' => 'COP', 'items' => [
    ['key' => 'consulta', 'concept' => 'Consulta inicial', 'amount' => '80000', 'kind' => 'payment'],
    ['key' => 'plan', 'concept' => 'Plan mensual', 'amount' => '150000', 'kind' => 'deposit'],
]];

beforeEach(function () {
    $this->setUpTeamApprovals();
    $this->list = fn (?User $as = null): TestResponse => $this->actingAs($as ?? $this->owner)->getJson("{$this->api}/agent/permissions");
    $this->change = fn (string $what, string $mode, bool $understood = false, ?User $as = null): TestResponse => $this->actingAs($as ?? $this->owner)
        ->putJson("{$this->api}/agent/permissions/{$what}", ['mode' => $mode] + ($understood ? ['understood' => true] : []));
    $this->row = fn (string $key): ?array => collect(($this->list)()->assertOk()->json('items'))->firstWhere('key', $key);
    $this->is = fn (array $attrs) => ($this->in)(fn () => AgentSettings::query()->sole()->forceFill($attrs)->save());
    $this->now = fn (): AgentSettings => ($this->in)(fn () => AgentSettings::query()->sole());
    $this->pays = fn (string $currency = 'COP') => ($this->in)(fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'mode' => 'production', 'currency' => $currency,
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba']]));
    $this->agent = fn (string $key, array $more = []): AgentProfile => ($this->in)(function () use ($key, $more): AgentProfile {
        $agent = AgentProfile::query()->create($more + ['workspace_id' => $this->ws->id, 'key' => $key, 'name' => ucfirst($key), 'role' => 'custom', 'status' => 'active', 'position' => 1]);
        $agent->forceFill(['published' => $agent->snapshot()])->save();

        return $agent;
    });
    $this->draft = fn (array $settings) => $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", $settings + ['draft' => true, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6])->assertOk();
    $this->publish = fn (): array => $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/publish")->assertOk()->json('version');
    // Un negocio que ya publicó alguna vez: tiene historial.
    $this->published = function (): void {
        ($this->draft)(['scope' => 'Pinturas y herramientas']);
        ($this->publish)();
    };
});

it('sin tocar nada, dice lo que el agente ya hacía: el cupón y el cobro por su cuenta, las citas con el cliente', function () {
    $this->connectedSite($this->ws);
    bookingService($this->ws);
    ($this->pays)();
    ($this->is)(['discount_rules' => PERM_COUPON, 'charges' => PERM_CHARGES]);
    $r = ($this->list)()->assertOk()->assertJsonPath('can_manage', true)->assertJsonPath('alone_understood', false);
    expect(array_column($r->json('items'), 'mode', 'key'))->toBe(['coupon' => 'alone', 'charge' => 'alone', 'quote' => 'off', 'open_case' => 'off', 'cancel_appointment' => 'customer', 'reschedule_appointment' => 'customer'])
        ->and(array_column($r->json('items'), 'name'))->toBe(['Dar un cupón', 'Mandar un cobro', 'Cotizar', 'Abrir un caso', 'Cancelar una cita', 'Mover una cita'])
        ->and(array_filter(array_column($r->json('items'), 'needs')))->toBe([])->and(array_filter(array_column($r->json('items'), 'next')))->toBe([])
        ->and($r->json('items.0.detail'))->toBe(['offers' => [['coupon' => 'BIENVENIDA10', 'offer' => '10 % en tu primera compra', 'min' => '100000']]])
        ->and($r->json('items.1.detail'))->toBe(['items' => [['concept' => 'Consulta inicial', 'amount' => '80000.00', 'kind' => 'payment'], ['concept' => 'Plan mensual', 'amount' => '150000.00', 'kind' => 'deposit']],
            'more' => 0, 'currency' => 'COP', 'packages' => []])
        // Leerla no cambia nada.
        ->and(($this->now)()->permissions)->toBeNull();
});

it('a cada negocio le salen las suyas: sin tienda no hay cupón y sin agenda no hay citas', function () {
    expect(array_column(($this->list)()->json('items'), 'key'))->toBe(['charge', 'quote', 'open_case']);
    bookingService($this->ws);
    expect(array_column(($this->list)()->json('items'), 'key'))->toBe(['charge', 'quote', 'open_case', 'cancel_appointment', 'reschedule_appointment']);
    ($this->change)('coupon', 'team')->assertStatus(422)->assertJsonPath('error', 'setup')->assertJsonPath('message', 'Conecta tu tienda en Conexiones para que tu agente dé cupones.');
    [$site] = $this->connectedSite($this->ws);
    expect(array_column(($this->list)()->json('items'), 'key'))->toBe(['coupon', 'charge', 'quote', 'open_case', 'cancel_appointment', 'reschedule_appointment']);
    // Un WordPress sin tienda no vende por la web: no da cupones.
    ($this->in)(fn () => $site->forceFill(['platform' => 'wordpress'])->save());
    expect(array_column(($this->list)()->json('items'), 'key'))->not->toContain('coupon');
});

it('apagar el cupón aquí es apagar el descuento, en lo publicado y en lo que está sin publicar, y no publica lo demás', function () {
    $this->connectedSite($this->ws);
    ($this->is)(['discount_rules' => PERM_COUPON]);
    ($this->published)();
    // Alguien cambia el texto del cupón y el tono, sin publicar.
    ($this->draft)(['discount_rules' => ['description' => '10 % por ser nuevo'] + PERM_COUPON, 'personality' => ['style' => 'direct']]);
    ($this->change)('coupon', 'off')->assertOk()->assertJsonPath('items.0.mode', 'off')->assertJsonPath('items.0.next', null)->assertJsonPath('items.0.needs', null);

    $s = ($this->now)();
    expect($s->discount_rules['enabled'])->toBeFalse()->and($s->discount_rules['coupon_code'])->toBe('BIENVENIDA10')->and($s->discount_rules['description'])->toBe('10 % en tu primera compra')
        ->and($s->personality['style'] ?? null)->not->toBe('direct');
    $draft = ($this->in)(fn () => AgentConfig::draftFields($s));
    expect($draft['discount_rules']['enabled'])->toBeFalse()->and($draft['discount_rules']['description'])->toBe('10 % por ser nuevo')->and($draft['personality']['style'])->toBe('direct');
    // La pantalla de siempre lo ve apagado, y publicar lo demás no lo vuelve a prender.
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/settings")->assertOk()->assertJsonPath('settings.discount_rules.enabled', false);
    ($this->publish)();
    expect(($this->now)()->discount_rules['enabled'])->toBeFalse()->and(($this->row)('coupon')['mode'])->toBe('off');

    ($this->change)('coupon', 'team')->assertOk()->assertJsonPath('items.0.mode', 'team');
    expect(($this->now)()->discount_rules)->toMatchArray(['enabled' => true, 'coupon_code' => 'BIENVENIDA10'])->and(($this->now)()->permissions['coupon'])->toBe('team');
    // Y al revés: si se apaga donde siempre, aquí sale apagada, con su permiso guardado.
    ($this->is)(['discount_rules' => ['enabled' => false] + PERM_COUPON]);
    expect(($this->row)('coupon'))->toMatchArray(['mode' => 'off', 'permission' => 'team']);
});

it('lo que está sin publicar se dice: hoy es una cosa y al publicar será otra', function () {
    $this->connectedSite($this->ws);
    ($this->published)();
    expect(($this->row)('coupon'))->toMatchArray(['mode' => 'off', 'needs' => 'setup']);
    ($this->draft)(['discount_rules' => PERM_COUPON]);
    expect(($this->row)('coupon'))->toMatchArray(['mode' => 'off', 'next' => 'alone', 'needs' => 'publish'])
        ->and(($this->row)('coupon')['detail']['offers'][0]['coupon'])->toBe('BIENVENIDA10');
    // Prenderlo desde aquí no publica un descuento que nadie revisó: queda sin publicar, con el permiso que se eligió.
    ($this->change)('coupon', 'team')->assertOk();
    expect(($this->row)('coupon'))->toMatchArray(['mode' => 'off', 'next' => 'team', 'needs' => 'publish']);
    ($this->publish)();
    expect(($this->row)('coupon'))->toMatchArray(['mode' => 'team', 'next' => null, 'needs' => null]);
});

it('con varios agentes, el cupón se apaga para todos y al prenderlo vuelve a quienes lo daban', function () {
    $this->connectedSite($this->ws);
    ($this->agent)('ventas', ['discount_rules' => ['coupon_code' => 'VENTAS15', 'description' => '15 % en pinturas'] + PERM_COUPON]);
    ($this->agent)('soporte', ['discount_rules' => ['enabled' => false]]);
    expect(($this->row)('coupon'))->toMatchArray(['mode' => 'alone', 'given_by' => ['Ventas']]);

    ($this->change)('coupon', 'off')->assertOk();
    $rules = fn (string $key): array => ($this->in)(function () use ($key): array {
        $a = AgentProfile::query()->where('key', $key)->sole();

        return [(bool) ($a->discount_rules['enabled'] ?? false), (bool) ($a->published['discount_rules']['enabled'] ?? false)];
    });
    expect($rules('ventas'))->toBe([false, false])->and(($this->row)('coupon'))->toMatchArray(['mode' => 'off', 'given_by' => []])
        ->and(($this->now)()->permissions['coupon_from'])->toBe(['ventas']);
    ($this->change)('coupon', 'customer')->assertOk();
    expect($rules('ventas'))->toBe([true, true])->and($rules('soporte'))->toBe([false, false])->and(($this->now)()->discount_rules['enabled'])->toBeFalse()
        ->and(($this->row)('coupon'))->toMatchArray(['mode' => 'customer', 'given_by' => ['Ventas']])->and(($this->now)()->permissions)->toBe(['coupon' => 'customer']);
});

it('los cobros se prenden y se apagan donde siempre, y dice qué falta para cobrar', function () {
    expect(($this->row)('charge'))->toMatchArray(['mode' => 'off', 'needs' => 'setup']);
    ($this->change)('charge', 'team')->assertStatus(422)->assertJsonPath('error', 'setup')->assertJsonPath('message', 'Escribe qué puede cobrar y cuánto en Agente → Cómo atiende → Cobros.');
    ($this->is)(['charges' => ['enabled' => false] + PERM_CHARGES]);
    expect(($this->row)('charge'))->toMatchArray(['mode' => 'off', 'needs' => null]);

    ($this->change)('charge', 'team')->assertOk();
    expect(($this->now)()->chargeRules())->toMatchArray(['enabled' => true, 'currency' => 'COP'])->and(($this->now)()->chargeRules()['items'])->toHaveCount(2)
        // Prendida, pero sin una cuenta no puede cobrar; y en otra moneda, tampoco.
        ->and(($this->row)('charge'))->toMatchArray(['mode' => 'team', 'needs' => 'account']);
    ($this->pays)('USD');
    expect(($this->row)('charge')['needs'])->toBe('currency');
    ($this->in)(fn () => PaymentAccount::query()->update(['currency' => 'COP']));
    expect(($this->row)('charge')['needs'])->toBeNull();
    ($this->change)('charge', 'off')->assertOk();
    expect(($this->now)()->chargeRules()['enabled'])->toBeFalse()->and(($this->now)()->chargeRules()['items'])->toHaveCount(2)->and(($this->row)('charge'))->toMatchArray(['mode' => 'off', 'permission' => 'team']);
});

it('cotizar viene apagado (0.92.0), y para mandarlas sin que el equipo las vea hay que decir hasta cuánto', function () {
    $set = fn (array $body): TestResponse => $this->actingAs($this->owner)->putJson("{$this->api}/agent/permissions/quote", $body);
    expect(($this->row)('quote'))->toMatchArray(['mode' => 'off', 'needs' => null, 'detail' => ['limit' => null, 'currency' => 'COP']]);
    ($this->change)('quote', 'team')->assertOk();
    expect(($this->row)('quote'))->toMatchArray(['mode' => 'team', 'needs' => null]);
    foreach (['customer', 'alone'] as $mode) {
        $set(['mode' => $mode, 'understood' => true])->assertStatus(422)->assertJsonPath('error', 'limit')->assertJsonPath('message', 'Escribe hasta cuánto puede cotizar sin que tu equipo la vea.');
    }
    $set(['mode' => 'alone', 'limit' => '0'])->assertStatus(422)->assertJsonValidationErrors('limit');
    $set(['mode' => 'alone', 'limit' => '500000'])->assertStatus(422)->assertJsonPath('error', 'alone_needs_ok');
    expect(($this->row)('quote')['mode'])->toBe('team')->and(($this->row)('quote')['detail']['limit'])->toBeNull();
    $set(['mode' => 'alone', 'limit' => '500000', 'understood' => true])->assertOk();
    expect(($this->row)('quote'))->toMatchArray(['mode' => 'alone', 'needs' => null, 'detail' => ['limit' => '500000.00', 'currency' => 'COP']]);
    // Cambiar solo el valor también queda, en la fila y en la actividad; repetirlo no es un cambio.
    $set(['mode' => 'alone', 'limit' => '800000'])->assertOk();
    $set(['mode' => 'alone', 'limit' => '800000.00'])->assertOk();
    $logs = ($this->in)(fn () => AuditLog::query()->where('action', 'agent.permission_changed')->orderBy('id')->get());
    expect(($this->row)('quote')['detail']['limit'])->toBe('800000.00')->and($logs)->toHaveCount(3)
        ->and($logs[2]->changes)->toBe(['what' => 'Cotizar', 'before' => ['permission' => 'alone', 'limit' => '$500.000'], 'after' => ['permission' => 'alone', 'limit' => '$800.000']]);
    expect(json_encode($this->actingAs($this->owner)->getJson("{$this->api}/audit-logs")->assertOk()->json(), JSON_UNESCAPED_UNICODE))->toContain('Hasta cuánto')->toContain('$800.000');
    // Al pasarla al equipo y volver, recuerda el valor. Con otra moneda, ese número ya no dice nada.
    ($this->change)('quote', 'team')->assertOk();
    ($this->change)('quote', 'customer')->assertOk();
    expect(($this->row)('quote')['detail']['limit'])->toBe('800000.00');
    ($this->in)(fn () => $this->ws->forceFill(['currency' => 'MXN'])->save());
    expect(($this->row)('quote'))->toMatchArray(['mode' => 'customer', 'needs' => 'limit', 'detail' => ['limit' => null, 'currency' => 'MXN']]);
    // Sin la habilidad no hay qué permitir.
    ($this->is)(['skills' => ['quotes' => false]]);
    expect(($this->row)('quote')['needs'])->toBe('skill');
    ($this->change)('quote', 'team')->assertStatus(422)->assertJsonPath('error', 'skill')->assertJsonPath('message', 'Tu agente no cotiza. Prende «Cotizar» en Agente → Cómo atiende → Habilidades.');
    ($this->change)('quote', 'off')->assertOk();
});

it('abrir casos viene apagado (0.92.0); al prenderlo se dice cuándo, con las palabras del negocio, y se ve a quién le llegan', function () {
    $set = fn (array $body): TestResponse => $this->actingAs($this->owner)->putJson("{$this->api}/agent/permissions/open_case", $body);
    $normal = 'Cuando reclama por algo que no se puede resolver en el chat: algo dañado, un cobro equivocado o un servicio mal hecho.';
    expect(($this->row)('open_case'))->toMatchArray(['mode' => 'off', 'needs' => null, 'next' => null])
        ->and(($this->row)('open_case')['detail'])->toMatchArray(['when' => $normal, 'default' => $normal, 'custom' => false, 'to' => null, 'complaints_pass' => false]);
    ($this->change)('open_case', 'customer')->assertOk();
    expect(($this->row)('open_case'))->toMatchArray(['mode' => 'customer', 'needs' => null]);
    // «La usa sola» pide lo mismo que las demás, y un texto larguísimo no cabe en cada respuesta.
    $set(['mode' => 'alone'])->assertStatus(422)->assertJsonPath('error', 'alone_needs_ok');
    $set(['mode' => 'customer', 'when' => str_repeat('a', 501)])->assertStatus(422)->assertJsonValidationErrors('when');
    // Cambiar cuándo queda en la fila y en la actividad; repetirlo no es un cambio, y vacío vuelve al de siempre.
    $set(['mode' => 'customer', 'when' => ' Cuando algo llegó dañado o incompleto. '])->assertOk();
    $set(['mode' => 'customer', 'when' => 'Cuando algo llegó dañado o incompleto.'])->assertOk();
    $logs = ($this->in)(fn () => AuditLog::query()->where('action', 'agent.permission_changed')->orderBy('id')->get());
    expect(($this->row)('open_case')['detail'])->toMatchArray(['when' => 'Cuando algo llegó dañado o incompleto.', 'default' => $normal, 'custom' => true])->and($logs)->toHaveCount(2)
        ->and($logs[1]->changes)->toBe(['what' => 'Abrir un caso', 'before' => ['permission' => 'customer', 'case_when' => $normal], 'after' => ['permission' => 'customer', 'case_when' => 'Cuando algo llegó dañado o incompleto.']]);
    expect(json_encode($this->actingAs($this->owner)->getJson("{$this->api}/audit-logs")->assertOk()->json(), JSON_UNESCAPED_UNICODE))->toContain('Cuándo abre un caso')->toContain('dañado o incompleto');
    ($this->change)('open_case', 'off')->assertOk();
    expect(($this->row)('open_case'))->toMatchArray(['mode' => 'off'])->and(($this->row)('open_case')['detail']['custom'])->toBeTrue();
    $set(['mode' => 'team', 'when' => ''])->assertOk();
    expect(($this->row)('open_case')['detail'])->toMatchArray(['when' => $normal, 'custom' => false])->and(($this->now)()->permissions)->toBe(['open_case' => 'team']);
    // A quién le llegan se elige en los casos, y aquí se ve. Si las quejas pasan derecho a una persona, el agente no alcanza a preguntar.
    $this->actingAs($this->owner)->patchJson("{$this->api}/cases/settings", ['owner' => $this->owner->publicId()])->assertOk();
    ($this->is)(['handoff_rules' => ['intents' => ['complaint']] + (array) ($this->now)()->handoff_rules]);
    expect(($this->row)('open_case')['detail'])->toMatchArray(['to' => ['type' => 'person', 'id' => $this->owner->publicId(), 'name' => $this->owner->name], 'complaints_pass' => true]);
});

it('las citas tienen aquí su único interruptor', function () {
    bookingService($this->ws);
    ($this->change)('cancel_appointment', 'off')->assertOk();
    expect(($this->row)('cancel_appointment')['mode'])->toBe('off')->and(($this->row)('reschedule_appointment')['mode'])->toBe('customer')
        ->and(($this->now)()->permissions)->toBe(['cancel_appointment' => 'off']);
    ($this->change)('cancel_appointment', 'team')->assertOk();
    expect(($this->row)('cancel_appointment')['mode'])->toBe('team');
    // Sin la habilidad de agendar no hay qué permitir: se dice dónde se prende.
    ($this->is)(['skills' => ['booking' => false]]);
    expect(($this->row)('cancel_appointment')['needs'])->toBe('skill');
    ($this->change)('cancel_appointment', 'customer')->assertStatus(422)->assertJsonPath('error', 'skill');
});

it('si falta una habilidad, el aviso la nombra como sale en la pantalla', function () {
    $this->connectedSite($this->ws);
    bookingService($this->ws);
    ($this->is)(['discount_rules' => PERM_COUPON, 'skills' => ['cart' => false, 'booking' => false]]);
    $shown = json_decode((string) file_get_contents(resource_path('js/locales/es-CO/agent.json')), true)['agent']['studio']['skills']['items'];
    foreach (['coupon' => 'cart', 'cancel_appointment' => 'booking', 'reschedule_appointment' => 'booking'] as $what => $skill) {
        expect(($this->change)($what, 'team')->assertStatus(422)->assertJsonPath('error', 'skill')->json('message'))->toContain("«{$shown[$skill]['title']}»");
    }
});

it('«La usa sola» en algo que cambia algo se confirma la primera vez, y nunca más', function () {
    bookingService($this->ws);
    ($this->change)('cancel_appointment', 'alone')->assertStatus(422)->assertJsonPath('error', 'alone_needs_ok');
    expect(($this->row)('cancel_appointment')['mode'])->toBe('customer');
    ($this->change)('cancel_appointment', 'alone', true)->assertOk()->assertJsonPath('alone_understood', true);
    ($this->change)('reschedule_appointment', 'alone')->assertOk();
    $action = $this->teamAction(['tested_hash' => 'v1', 'test_result' => ['ok' => true]]);
    ($this->change)($action->publicId(), 'alone')->assertOk()->assertJsonPath('action.mode', 'alone')->assertJsonPath('action.permission', 'alone');
    // Es de cada persona: a otra administradora se le explica.
    $other = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    ($this->change)('cancel_appointment', 'team', as: $other)->assertOk()->assertJsonPath('alone_understood', false);
    ($this->change)('cancel_appointment', 'alone', as: $other)->assertStatus(422)->assertJsonPath('error', 'alone_needs_ok');
});

it('el permiso de una acción cambia en el momento, sin volver a borrador ni pedir otra prueba', function () {
    $action = $this->teamAction(['permission' => 'customer', 'tested_hash' => 'v1', 'test_result' => ['ok' => true]]);
    ($this->change)($action->publicId(), 'team')->assertOk()->assertJsonPath('action.mode', 'team')->assertJsonPath('action.status', 'active');
    ($this->change)($action->publicId(), 'off')->assertOk()->assertJsonPath('action.mode', 'off')->assertJsonPath('action.status', 'paused')->assertJsonPath('action.permission', 'team');
    ($this->change)($action->publicId(), 'customer')->assertOk()->assertJsonPath('action.mode', 'customer')->assertJsonPath('action.status', 'active');
    expect(($this->in)(fn () => $action->refresh()->version_hash))->toBe('v1');
});

it('una acción que no se ha probado como está no se prende, y una que solo consulta no le pide nada al cliente', function () {
    $draft = $this->teamAction(['status' => 'draft']);
    ($this->change)($draft->publicId(), 'team')->assertStatus(422)->assertJsonPath('error', 'untested')->assertJsonPath('message', 'Prueba la acción como está ahora y, si sale bien, préndela.');
    ($this->change)($draft->publicId(), 'off')->assertOk()->assertJsonPath('action.status', 'draft');
    $read = $this->teamAction(['key' => 'consultar', 'kind' => 'read', 'permission' => 'alone', 'tested_hash' => 'v1', 'test_result' => ['ok' => true]]);
    ($this->change)($read->publicId(), 'customer')->assertStatus(422)->assertJsonPath('error', 'read_only');
    // Una que solo consulta puede usarse sola sin explicar nada.
    ($this->change)($read->publicId(), 'team')->assertOk();
    ($this->change)($read->publicId(), 'alone')->assertOk()->assertJsonPath('action.mode', 'alone');
    ($this->change)('aga_'.str_repeat('0', 26), 'team')->assertNotFound();
    ($this->change)('borrar_todo', 'team')->assertNotFound();
    ($this->change)('coupon', 'siempre')->assertStatus(422)->assertJsonValidationErrors('mode');
});

it('lo que esperaba el «Sí» de un cliente vence cuando pasa al equipo o se apaga', function (string $mode, bool $expires) {
    bookingService($this->ws);
    $action = $this->teamAction(['permission' => 'customer', 'tested_hash' => 'v1', 'test_result' => ['ok' => true]]);
    $run = fn (?string $id, string $key): AgentActionRun => ($this->in)(fn () => AgentActionRun::query()->create(['workspace_id' => $this->ws->id, 'action_id' => $id, 'action_key' => $key, 'action_name' => $key, 'kind' => 'write',
        'contact_id' => $this->contact->id, 'input' => ['dia' => 'viernes'], 'status' => 'awaiting_confirmation', 'is_test' => false, 'expires_at' => now()->addHours(12)]));
    $mine = $run($action->id, 'reservar');
    $own = $run(null, OwnThings::action(OwnThings::CANCEL, 'customer')->key);
    $other = $run(null, OwnThings::action(OwnThings::MOVE, 'customer')->key);
    ($this->change)($action->publicId(), $mode, true)->assertOk();
    ($this->change)('cancel_appointment', $mode, true)->assertOk();
    $status = fn (AgentActionRun $r): string => ($this->in)(fn () => AgentActionRun::query()->findOrFail($r->id)->status);
    expect([$status($mine), $status($own)])->toBe($expires ? ['expired', 'expired'] : ['awaiting_confirmation', 'awaiting_confirmation'])->and($status($other))->toBe('awaiting_confirmation');
})->with(['al equipo' => ['team', true], 'apagada' => ['off', true], 'la usa sola' => ['alone', false]]);

it('lo ve quien atiende y lo cambia quien administra', function () {
    $agent = $this->teammate(WorkspaceRole::Agent);
    ($this->list)($agent)->assertOk()->assertJsonPath('can_manage', false);
    ($this->change)('charge', 'team', as: $agent)->assertForbidden();
    ($this->list)($this->teammate(WorkspaceRole::Viewer, 'Rita'))->assertForbidden();
});

it('en la actividad del negocio queda quién lo cambió, con el antes y el después en palabras', function () {
    bookingService($this->ws);
    ($this->change)('cancel_appointment', 'team')->assertOk();
    $action = $this->teamAction(['permission' => 'customer', 'tested_hash' => 'v1', 'test_result' => ['ok' => true]]);
    ($this->change)($action->publicId(), 'off')->assertOk();
    ($this->change)('cancel_appointment', 'team')->assertOk(); // Lo mismo no es un cambio.
    $logs = ($this->in)(fn () => AuditLog::query()->where('action', 'agent.permission_changed')->orderBy('id')->get());
    expect($logs)->toHaveCount(2)->and($logs[0]->user_id)->toBe($this->owner->id)
        ->and($logs[0]->changes)->toBe(['what' => 'Cancelar una cita', 'before' => ['permission' => 'customer'], 'after' => ['permission' => 'team']])
        ->and($logs[1]->changes)->toBe(['before' => ['permission' => 'customer'], 'after' => ['permission' => 'off'], 'subject_name' => 'Reservar un cupo']);
    $page = json_encode($this->actingAs($this->owner)->getJson("{$this->api}/audit-logs")->assertOk()->json(), JSON_UNESCAPED_UNICODE);
    expect($page)->toContain('Cambió el permiso de algo que hace el agente')->toContain('Le pregunta a tu equipo')->toContain('Cancelar una cita');
});

it('deshacer una publicación de después no vuelve a prender un cupón que se apagó', function () {
    $this->connectedSite($this->ws);
    ($this->is)(['discount_rules' => PERM_COUPON]);
    ($this->published)();
    ($this->change)('coupon', 'off')->assertOk();
    $switch = ($this->in)(fn () => AgentVersion::query()->orderByDesc('number')->first());
    expect($switch->source)->toBe('switch');
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/config/versions")->assertOk()->assertJsonPath('versions.0.source', 'switch')->assertJsonPath('versions.0.can_undo', false);

    ($this->draft)(['personality' => ['style' => 'direct']]);
    $version = ($this->publish)();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/versions/{$version['id']}/undo")->assertOk();
    expect(($this->now)()->discount_rules['enabled'])->toBeFalse()->and(($this->now)()->personality['style'] ?? null)->not->toBe('direct');
    // Las citas y los permisos no son parte de las versiones: no dejan una.
    bookingService($this->ws);
    $before = ($this->in)(fn () => AgentVersion::query()->count());
    ($this->change)('cancel_appointment', 'team')->assertOk();
    expect(($this->in)(fn () => AgentVersion::query()->count()))->toBe($before);
});
