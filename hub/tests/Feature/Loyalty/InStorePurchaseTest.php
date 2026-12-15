<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Loyalty\Actions\EvaluateTier;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Domain\Loyalty\Support\InStore;
use App\Domain\Loyalty\Support\MemberHistory;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Referrals\Models\AffiliateConversion;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/LoyaltyFixtures.php';

/*
 * Puntos por compras en el local desde la bandeja (0.56.0, modulos.md M13): el panel del chat muestra la vista previa,
 * la suma usa la regla del programa con el multiplicador del nivel, es idempotente y tiene tope; un administrador la
 * anula desde el libro del contacto dentro de 30 días. No es un pedido ni una venta atribuida.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
    $this->program = loyaltyProgram($this->ws, ['earn_rules' => ['in_store' => ['enabled' => true, 'max_amount' => '500000.00']]]);
    $this->tiers = loyaltyTiers($this->ws, $this->program);
    // Plata desde cero: al recalcular el nivel después de cada suma, Ana sigue en Plata (×1,5).
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->tiers[1]->forceFill(['threshold' => '0'])->save());
    $this->contact = loyaltyContact($this->ws, ['first_name' => 'Ana', 'tier_id' => $this->tiers[1]->id]); // Plata ×1,5
    [$this->account, $this->chat] = app(CurrentWorkspace::class)->run($this->ws, function () {
        $account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => '3001']);

        return [$account, Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $account->id, 'status' => 'open'])];
    });
    $this->api = "/api/w/{$this->ws->publicId()}";
});

function inStoreCredit($test, array $body = [], $user = null, ?Conversation $chat = null)
{
    return $test->actingAs($user ?? $test->owner)->postJson("{$test->api}/inbox/conversations/".($chat ?? $test->chat)->publicId().'/in-store-purchases',
        $body + ['amount' => '85000', 'idempotency_key' => 'clave-compra-0001']);
}

function inStoreIn($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

it('muestra la vista previa en el panel y suma los puntos con el multiplicador del nivel, sin crear un pedido', function () {
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/panel")->assertOk();
    expect($panel->json('in_store'))->toBe(['max_amount' => '500000.00', 'currency_name' => 'Puntos Pintor', 'currency_singular' => 'Punto Pintor', 'points_per' => 1, 'amount_per' => '1000.00', 'multiplier' => 1.5]);

    // 85.000 / 1.000 × 1 × 1,5 = 127,5 → 127.
    $res = inStoreCredit($this, ['note' => 'Factura 1234, llamó del 300 123 4567'])->assertCreated();
    expect($res->json('points'))->toBe(127)->and($res->json('balance'))->toBe(127)->and($res->json('entry.reason'))->toBe('in_store');
    $entry = inStoreIn($this, fn () => LedgerEntry::query()->sole());
    expect($entry->reason)->toBe(InStore::REASON)->and($entry->status)->toBe('confirmed')->and($entry->ref_type)->toBe('in_store')
        ->and($entry->expires_at?->toDateString())->toBe('2027-12-10')
        ->and($this->contact->fresh()->points_balance)->toBe(127);

    // Actividad: quién y cuánto, y la nota sin números largos.
    $audit = DB::table('audit_logs')->where('action', 'loyalty.in_store_credited')->sole();
    $changes = json_decode((string) $audit->changes, true);
    expect($audit->user_id)->toBe($this->owner->id)->and($audit->workspace_id)->toBe($this->ws->id)
        ->and($changes['amount'])->toBe('85000.00')->and($changes['points'])->toBe(127)->and($changes['contact'])->toBe($this->contact->publicId())
        ->and($changes['note'])->toContain('Factura')->not->toContain('300 123 4567');

    // No es un pedido ni una venta atribuida; sí está en el historial del contacto.
    expect(inStoreIn($this, fn () => Order::query()->count()))->toBe(0)
        ->and(inStoreIn($this, fn () => AffiliateConversion::query()->count()))->toBe(0)
        ->and(inStoreIn($this, fn () => MemberHistory::for($this->contact->id, 'America/Bogota'))[0])->toMatchArray(['points' => 127, 'label' => 'Compra en el local', 'state' => 'confirmed']);
    $ledger = $this->actingAs($this->owner)->getJson("{$this->api}/loyalty/contacts/{$this->contact->publicId()}")->assertOk();
    expect($ledger->json('ledger.0.in_store'))->toBe(['amount' => '85000.00', 'note' => $changes['note'], 'by' => $this->owner->name, 'voided' => false, 'voidable' => true]);
});

it('es idempotente con la misma clave y aplica la campaña de puntos activa', function () {
    $first = inStoreCredit($this)->assertCreated()->json('entry.id');
    $again = inStoreCredit($this)->assertOk();
    expect($again->json('entry.id'))->toBe($first)->and($again->json('points'))->toBe(127)
        ->and(inStoreIn($this, fn () => LedgerEntry::query()->count()))->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'loyalty.in_store_credited')->count())->toBe(1);

    // Puntos dobles hoy: 85 × 1,5 × 2 = 255.
    inStoreIn($this, fn () => $this->program->forceFill(['earn_rules' => array_replace((array) $this->program->earn_rules, [
        'campaigns' => [['name' => 'Doble', 'multiplier' => 2, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']],
    ])])->save());
    app(DatabaseLoyaltyLedger::class)->forgetProgram();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/panel")->json('in_store.multiplier'))->toEqual(3);
    expect(inStoreCredit($this, ['idempotency_key' => 'clave-compra-0002'])->assertCreated()->json('points'))->toBe(255);
});

it('respeta el tope por compra, la opción apagada y el programa inactivo', function () {
    inStoreCredit($this, ['amount' => '500000.01'])->assertUnprocessable()->assertJsonValidationErrors('amount');
    inStoreCredit($this, ['amount' => '500000'])->assertCreated();
    inStoreCredit($this, ['amount' => '0', 'idempotency_key' => 'clave-compra-0003'])->assertUnprocessable();
    inStoreCredit($this, ['amount' => '500', 'idempotency_key' => 'clave-compra-0004'])->assertUnprocessable()->assertJsonValidationErrors('amount');
    inStoreCredit($this, ['idempotency_key' => 'corta'])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    inStoreCredit($this, ['note' => str_repeat('a', 301), 'idempotency_key' => 'clave-compra-0005'])->assertUnprocessable()->assertJsonValidationErrors('note');

    inStoreIn($this, fn () => $this->program->forceFill(['earn_rules' => array_replace((array) $this->program->earn_rules, ['in_store' => ['enabled' => false, 'max_amount' => '500000.00']])])->save());
    app(DatabaseLoyaltyLedger::class)->forgetProgram();
    inStoreCredit($this, ['idempotency_key' => 'clave-compra-0006'])->assertUnprocessable()->assertJsonValidationErrors('amount');
    expect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/panel")->json('in_store'))->toBeNull();

    inStoreIn($this, fn () => $this->program->forceFill(['status' => 'paused', 'earn_rules' => array_replace((array) $this->program->earn_rules, ['in_store' => ['enabled' => true, 'max_amount' => '500000.00']])])->save());
    app(DatabaseLoyaltyLedger::class)->forgetProgram();
    inStoreCredit($this, ['idempotency_key' => 'clave-compra-0007'])->assertUnprocessable();
    expect(inStoreIn($this, fn () => LedgerEntry::query()->count()))->toBe(1);
});

it('se enciende desde el programa solo con tope, apagada por defecto, y guardar el programa sin ella no la borra', function () {
    $fresh = $this->userWith2fa();
    $ws = $this->workspaceFor($fresh, 'Otra tienda');
    $api = "/api/w/{$ws->publicId()}";
    $body = fn (array $earn = []) => ['currency_name' => 'Puntos', 'pending_days' => 15, 'earn_rules' => $earn + ['per_amount' => ['points' => 1, 'amount' => 1000]]];

    $this->actingAs($fresh)->putJson("{$api}/loyalty/program", $body())->assertOk()->assertJsonPath('program.earn_rules.in_store', ['enabled' => false, 'max_amount' => null]);
    $this->actingAs($fresh)->putJson("{$api}/loyalty/program", $body(['in_store' => ['enabled' => true]]))->assertUnprocessable()->assertJsonValidationErrors('earn_rules.in_store.max_amount');
    $this->actingAs($fresh)->putJson("{$api}/loyalty/program", $body(['in_store' => ['enabled' => true, 'max_amount' => 0]]))->assertUnprocessable();
    $this->actingAs($fresh)->putJson("{$api}/loyalty/program", $body(['in_store' => ['enabled' => true, 'max_amount' => 300000]]))->assertOk()
        ->assertJsonPath('program.earn_rules.in_store', ['enabled' => true, 'max_amount' => '300000.00']);
    // Un guardado sin la clave (una versión anterior de la pantalla) la conserva.
    $this->actingAs($fresh)->putJson("{$api}/loyalty/program", $body())->assertOk()->assertJsonPath('program.earn_rules.in_store.enabled', true);
    $audit = json_decode((string) DB::table('audit_logs')->where('workspace_id', $ws->id)->where('action', 'loyalty.program_saved')->latest('id')->value('changes'), true);
    expect($audit['in_store'])->toBe(['enabled' => true, 'max_amount' => '300000.00']);
});

it('suma quien atiende el chat; quien no lo ve o no usa la bandeja, no', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $other = $this->addMember($this->ws, WorkspaceRole::Agent);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    inStoreIn($this, fn () => $this->chat->forceFill(['assignee_id' => $agent->id])->save());

    inStoreCredit($this, [], $viewer)->assertForbidden();
    inStoreCredit($this, [], $other)->assertNotFound();
    inStoreCredit($this, [], $agent)->assertCreated();
    expect(DB::table('audit_logs')->where('action', 'loyalty.in_store_credited')->value('user_id'))->toBe($agent->id);
});

it('un administrador anula la suma dentro de 30 días desde el libro del contacto; nadie más', function () {
    $entry = inStoreCredit($this)->assertCreated()->json('entry.id');
    $url = "{$this->api}/loyalty/contacts/{$this->contact->publicId()}/in-store-purchases/{$entry}/void";
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, twoFactor: true);

    // Marketing ve el libro, pero no puede anular.
    expect($this->actingAs($marketing)->getJson("{$this->api}/loyalty/contacts/{$this->contact->publicId()}")->json('ledger.0.in_store.voidable'))->toBeFalse();
    $this->actingAs($marketing)->postJson($url)->assertForbidden();
    $this->actingAs($agent)->postJson($url)->assertForbidden();

    $this->travel(29)->days();
    $void = $this->actingAs($admin)->postJson($url)->assertCreated();
    expect($void->json('entry.reason'))->toBe('in_store_void')->and($void->json('entry.delta'))->toBe(-127)->and($void->json('balance'))->toBe(0);
    // Anular dos veces devuelve la misma anulación.
    expect($this->actingAs($admin)->postJson($url)->assertOk()->json('entry.id'))->toBe($void->json('entry.id'));
    expect(DB::table('audit_logs')->where('action', 'loyalty.in_store_voided')->sole()->user_id)->toBe($admin->id);
    $ledger = $this->actingAs($admin)->getJson("{$this->api}/loyalty/contacts/{$this->contact->publicId()}")->json('ledger');
    expect($ledger[0]['reason'])->toBe('in_store_void')->and($ledger[1]['in_store'])->toMatchArray(['voided' => true, 'voidable' => false])
        ->and(inStoreIn($this, fn () => MemberHistory::for($this->contact->id, 'America/Bogota'))[0])->toMatchArray(['points' => -127, 'label' => 'Anulamos una compra en el local']);

    // Pasados 30 días, ya no.
    $late = inStoreCredit($this, ['idempotency_key' => 'clave-compra-0101'])->assertCreated()->json('entry.id');
    $this->travel(31)->days();
    $this->actingAs($admin)->postJson("{$this->api}/loyalty/contacts/{$this->contact->publicId()}/in-store-purchases/{$late}/void")->assertUnprocessable();

    // Solo compras en el local, y del mismo contacto.
    $manual = inStoreIn($this, fn () => app(DatabaseLoyaltyLedger::class)->manualPoints($this->contact->id, 50, 'manual', 'manual:prueba'));
    $this->actingAs($admin)->postJson("{$this->api}/loyalty/contacts/{$this->contact->publicId()}/in-store-purchases/{$manual->publicId()}/void")->assertNotFound();
    $otro = loyaltyContact($this->ws, ['first_name' => 'Luis']);
    $this->actingAs($admin)->postJson("{$this->api}/loyalty/contacts/{$otro->publicId()}/in-store-purchases/{$late}/void")->assertNotFound();
});

it('la anulación deja de contar para el nivel por puntos', function () {
    inStoreIn($this, fn () => LoyaltyTier::query()->where('program_id', $this->program->id)->update(['threshold_type' => 'points_12m']));
    inStoreIn($this, function () {
        LoyaltyTier::query()->where('id', $this->tiers[1]->id)->update(['threshold' => '100']);
        LoyaltyTier::query()->where('id', $this->tiers[2]->id)->update(['threshold' => '1000']);
    });
    $entry = inStoreCredit($this)->assertCreated()->json('entry.id');
    expect(inStoreIn($this, fn () => EvaluateTier::metrics($this->contact->id))['points_12m'])->toBe(127.0);
    $this->actingAs($this->owner)->postJson("{$this->api}/loyalty/contacts/{$this->contact->publicId()}/in-store-purchases/{$entry}/void")->assertCreated();
    expect(inStoreIn($this, fn () => EvaluateTier::metrics($this->contact->id))['points_12m'])->toBe(0.0)
        ->and($this->contact->fresh()->tier_id)->toBe($this->tiers[0]->id);
});
