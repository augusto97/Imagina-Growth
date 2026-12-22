<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Loyalty\Actions\EvaluateTier;
use App\Domain\Loyalty\Actions\ProfileRewards;
use App\Domain\Loyalty\Actions\RecalculateAllTiers;
use App\Domain\Loyalty\Jobs\SyncTierToSite;
use App\Ingest\HubEvents;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/LoyaltyFixtures.php';

/*
 * Niveles VIP de todos por lotes (0.42.0, docs/rendimiento.md): las métricas de 12 meses de cada lote salen en dos
 * consultas agrupadas y solo quien cambia de nivel escribe. El resultado es el mismo que contacto por contacto.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->program = loyaltyProgram($this->ws);
    $this->tiers = loyaltyTiers($this->ws, $this->program);
});

function loyaltyPaidOrder(string $workspaceId, string $contactId, float $total, float $refunded, CarbonImmutable $at, string $status = 'completed'): void
{
    DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $workspaceId, 'site_id' => 'S1', 'external_id' => (string) random_int(1, 999_999_999),
        'contact_id' => $contactId, 'status' => $status, 'is_paid' => true, 'paid_at' => $at, 'currency' => 'COP',
        'total' => $total, 'total_ws' => $total, 'refunded' => $refunded, 'created_at' => $at, 'updated_at' => $at]);
}

it('recalcula los niveles de todos por lotes con el mismo resultado que uno por uno y en dos consultas de métricas', function () {
    $now = CarbonImmutable::parse('2026-12-10 12:00:00');
    [$bronce, $plata, $oro] = $this->tiers;
    $ids = [];
    foreach (range(1, 24) as $i) {
        $contact = loyaltyContact($this->ws);
        $ids[] = $contact->id;
        DB::table('contacts')->where('id', $contact->id)->update(['last_order_at' => $now->subDays(3)]);
        // Gasto variado: unos en Bronce, otros en Plata y Oro; un reembolso parcial y uno fuera de los 12 meses.
        loyaltyPaidOrder($this->ws->id, $contact->id, 100_000 * $i, $i % 5 === 0 ? 50_000 * $i : 0, $now->subDays($i));
        if ($i % 4 === 0) {
            loyaltyPaidOrder($this->ws->id, $contact->id, 3_000_000, 0, $now->subMonths(13));
        }
        if ($i % 6 === 0) {
            loyaltyPaidOrder($this->ws->id, $contact->id, 900_000, 0, $now->subDays(2), 'cancelled');
        }
    }
    // Ya tenía Oro y no compró en el año: baja a Bronce. Uno fusionado no cuenta.
    $old = loyaltyContact($this->ws);
    DB::table('contacts')->where('id', $old->id)->update(['tier_id' => $oro->id]);
    $merged = loyaltyContact($this->ws);
    DB::table('contacts')->where('id', $merged->id)->update(['merged_into_id' => $old->id, 'last_order_at' => $now]);
    // Otro espacio de trabajo con un contacto que gastó mucho: sus pedidos no se cuelan.
    $other = $this->workspaceFor($this->userWith2fa());
    loyaltyPaidOrder($other->id, $ids[0], 9_000_000, 0, $now->subDays(1));

    $expected = app(CurrentWorkspace::class)->run($this->ws, function () use ($ids, $old, $now, $bronce, $plata, $oro) {
        $out = [];
        foreach ([...$ids, $old->id] as $id) {
            $spend = EvaluateTier::metrics($id, $now)['spend_12m'];
            $out[$id] = $spend >= 2_000_000 ? $oro->id : ($spend >= 500_000 ? $plata->id : $bronce->id);
        }

        return $out;
    });

    $program = $this->program->fresh();
    $queries = [];
    DB::listen(function ($q) use (&$queries): void {
        $queries[] = $q->sql;
    });
    $changed = app(CurrentWorkspace::class)->run($this->ws, fn () => app(RecalculateAllTiers::class)->handle($program, $now));
    $count = function (string $needle) use (&$queries): int {
        return count(array_filter($queries, fn (string $sql) => str_contains($sql, $needle)));
    };

    $tiers = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->whereIn('id', [...$ids, $old->id])->pluck('tier_id', 'id')->all());
    expect($tiers)->toEqual($expected)
        ->and($changed)->toBe(25)
        ->and(collect($expected)->filter(fn ($t) => $t === $oro->id)->count())->toBeGreaterThan(0)
        ->and(collect($expected)->filter(fn ($t) => $t === $plata->id)->count())->toBeGreaterThan(0)
        ->and($expected[$old->id])->toBe($bronce->id)
        ->and(DB::table('contacts')->where('id', $merged->id)->value('tier_id'))->toBeNull()
        // Una consulta de pedidos y una de puntos por lote de 1.000, no dos por contacto.
        ->and($count('from `orders`'))->toBe(1)
        ->and($count('from `loyalty_ledger`'))->toBe(1)
        ->and($count('from `loyalty_programs`'))->toBe(0);

    // La vuelta siguiente no cambia a nadie y no escribe.
    $queries = [];
    $again = app(CurrentWorkspace::class)->run($this->ws, fn () => app(RecalculateAllTiers::class)->handle($program, $now));
    expect($again)->toBe(0)->and($count('update `contacts` set `tier_id`'))->toBe(0);
});

/** Una cuenta de la tienda («wc:77») de un contacto. */
function loyaltyStoreAccount($test, Contact $contact, string $ref): void
{
    DB::table('contact_identities')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'type' => 'customer_ref', 'value' => $test->site->id.':'.$ref]);
}

/** @return list<array<string, mixed>> lo que recibió la tienda con `customer.set_tier` */
function loyaltyTierCommands(): array
{
    return array_values(Http::recorded()->map(fn ($pair) => $pair[0]->data())->where('command', 'customer.set_tier')->map(fn ($d) => (array) $d['args'])->all());
}

it('quien baja y queda sin nivel pierde el rol en la tienda, igual que cuando se borran los niveles', function () {
    [$this->site] = $this->connectedSite($this->ws);
    loyaltyFakeSite();
    [$bronce, $plata, $oro] = $this->tiers;
    $run = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    // Plata es ahora el nivel más bajo: sin compras en el año no queda ninguno.
    $run(fn () => $bronce->delete());
    $ana = loyaltyContact($this->ws);
    loyaltyStoreAccount($this, $ana, 'wc:77');
    DB::table('contacts')->where('id', $ana->id)->update(['tier_id' => $plata->id]);
    $run(fn () => app(RecalculateAllTiers::class)->handle($this->program->fresh()));
    expect(DB::table('contacts')->where('id', $ana->id)->value('tier_id'))->toBeNull()
        ->and(loyaltyTierCommands())->toBe([['customer_ref' => 'wc:77']]);

    // El dueño borra los dos niveles que quedan: a cada quien se le quita el suyo, una vez.
    $beto = loyaltyContact($this->ws);
    loyaltyStoreAccount($this, $beto, 'wc:78');
    DB::table('contacts')->where('id', $beto->id)->update(['tier_id' => $oro->id]);
    $run(fn () => [$plata->delete(), $oro->delete()]);
    expect($run(fn () => app(RecalculateAllTiers::class)->handle($this->program->fresh())))->toBe(1)
        ->and(loyaltyTierCommands())->toBe([['customer_ref' => 'wc:77'], ['customer_ref' => 'wc:78']]);
});

it('un aviso atrasado no vuelve a poner un nivel que el cliente ya no tiene', function () {
    [$this->site] = $this->connectedSite($this->ws);
    loyaltyFakeSite();
    $ana = loyaltyContact($this->ws);
    loyaltyStoreAccount($this, $ana, 'wc:77');
    $send = fn (?string $tier) => SyncTierToSite::dispatchSync($this->ws->id, $this->site->id, 'wc:77', $tier);
    $send($this->tiers[2]->id);
    expect(loyaltyTierCommands())->toBe([]);
    DB::table('contacts')->where('id', $ana->id)->update(['tier_id' => $this->tiers[1]->id]);
    $send(null);
    expect(loyaltyTierCommands())->toBe([]);
    $send($this->tiers[1]->id);
    expect(loyaltyTierCommands())->toBe([['customer_ref' => 'wc:77', 'tier_key' => $this->tiers[1]->publicId(), 'tier_name' => 'Plata', 'role' => 'cliente_plata']]);
});

it('quien ya había quedado sin nivel antes de la 0.78.0 también pierde el rol, una sola vez', function () {
    [$this->site] = $this->connectedSite($this->ws);
    loyaltyFakeSite();
    $ana = loyaltyContact($this->ws);
    $beto = loyaltyContact($this->ws);
    loyaltyStoreAccount($this, $ana, 'wc:77');
    loyaltyStoreAccount($this, $beto, 'wc:78');
    app(CurrentWorkspace::class)->run($this->ws, function () use ($ana) {
        app(HubEvents::class)->emit($this->ws, 'tier.changed', ['from' => null, 'to' => $this->tiers[2]->publicId(), 'from_name' => null, 'to_name' => 'Oro', 'direction' => 'up'], $ana->id);
        $this->program->forceFill(['status' => 'paused'])->save();
    });
    $this->artisan('igr:loyalty:nightly')->assertSuccessful();
    $this->artisan('igr:loyalty:nightly')->assertSuccessful();
    expect(loyaltyTierCommands())->toBe([['customer_ref' => 'wc:77']]);
});

it('quien ya tenía nivel y crea su cuenta en la tienda recibe allí su nivel', function () {
    [$this->site] = $this->connectedSite($this->ws);
    loyaltyFakeSite();
    $ana = loyaltyContact($this->ws);
    DB::table('contacts')->where('id', $ana->id)->update(['tier_id' => $this->tiers[1]->id]);
    loyaltyStoreAccount($this, $ana, 'wc:77');
    app(CurrentWorkspace::class)->run($this->ws, function () use ($ana) {
        app(ProfileRewards::class)->handle($ana->id, 'profile.updated');
        app(ProfileRewards::class)->handle($ana->id, 'customer.registered');
    });
    expect(array_column(loyaltyTierCommands(), 'tier_key'))->toBe([$this->tiers[1]->publicId()]);
});
