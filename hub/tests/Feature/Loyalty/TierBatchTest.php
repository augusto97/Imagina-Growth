<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Loyalty\Actions\EvaluateTier;
use App\Domain\Loyalty\Actions\RecalculateAllTiers;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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
    expect($again)->toBe(0)->and($count('update `contacts` set `tier_id`'))->toBe(1);   // solo la limpieza de niveles borrados
});
