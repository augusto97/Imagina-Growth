<?php

use App\Domain\Contacts\Jobs\RecalculateContactStats;
use App\Domain\Contacts\Models\Contact;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/*
 * Contadores de compra del contacto y n.º de compra de cada pedido (hub/CLAUDE.md §5). Desde la 0.42.0 el número se
 * escribe con un solo UPDATE por contacto y solo en los pedidos que cambian (docs/rendimiento.md).
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->contact = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'lifecycle_stage' => 'visitor']));
});

function statsOrder(string $workspaceId, string $contactId, string $id, string $at, bool $paid = true, array $extra = []): string
{
    DB::table('orders')->insert($extra + ['id' => $id, 'workspace_id' => $workspaceId, 'site_id' => 'S1', 'external_id' => (string) random_int(1, 999_999_999),
        'contact_id' => $contactId, 'status' => $paid ? 'completed' : 'pending', 'is_paid' => $paid, 'paid_at' => $paid ? $at : null, 'currency' => 'COP',
        'total' => 100000, 'total_ws' => 100000, 'refunded' => 0, 'created_at' => $at, 'updated_at' => $at]);

    return $id;
}

function statsRun($test): array
{
    $queries = [];
    DB::listen(function ($q) use (&$queries): void {
        $queries[] = $q->sql;
    });
    app(CurrentWorkspace::class)->run($test->ws, fn () => (new RecalculateContactStats($test->ws->id, $test->contact->id))->handle());

    return $queries;
}

function statsNumbers(string $workspaceId): array
{
    return DB::table('orders')->where('workspace_id', $workspaceId)->orderBy('id')->get(['id', 'order_index', 'is_first_order'])
        ->mapWithKeys(fn ($o) => [$o->id => [$o->order_index, (bool) $o->is_first_order]])->all();
}

it('numera las compras con un solo UPDATE, en orden de fecha y luego de ID, y no escribe si nada cambió', function () {
    $ws = $this->ws->id;
    $c = $this->contact->id;
    $a = statsOrder($ws, $c, '01A', '2026-03-01 10:00:00');
    $b2 = statsOrder($ws, $c, '01C', '2026-04-01 10:00:00');
    $b1 = statsOrder($ws, $c, '01B', '2026-04-01 10:00:00');   // misma hora que 01C: va antes por el ID
    $unpaid = statsOrder($ws, $c, '01D', '2026-05-01 10:00:00', false, ['order_index' => 7, 'is_first_order' => true]);
    // Otro espacio de trabajo: la misma persona por error en un pedido ajeno no se renumera.
    $other = $this->workspaceFor($this->userWith2fa());
    $foreign = statsOrder($other->id, $c, '01Z', '2026-01-01 10:00:00', true, ['order_index' => 9]);

    $queries = statsRun($this);
    expect(statsNumbers($ws))->toBe([$a => [1, true], $b1 => [2, false], $b2 => [3, false], $unpaid => [null, false]])
        ->and(DB::table('orders')->where('id', $foreign)->value('order_index'))->toBe(9)
        ->and(count(array_filter($queries, fn ($sql) => str_starts_with(ltrim($sql), 'update `orders`') || str_starts_with(ltrim($sql), 'UPDATE orders'))))->toBe(2);
    $contact = DB::table('contacts')->where('id', $c)->first();
    expect((int) $contact->orders_count)->toBe(3)->and($contact->lifecycle_stage)->toBe('repeat')
        ->and((string) $contact->first_order_at)->toStartWith('2026-03-01')->and((string) $contact->last_order_at)->toStartWith('2026-04-01');

    // Sin cambios: el UPDATE del número no toca ninguna fila y el de los no pagados no corre sobre nada.
    $before = DB::table('orders')->where('workspace_id', $ws)->pluck('order_index', 'id')->all();
    statsRun($this);
    expect(statsNumbers($ws))->toBe([$a => [1, true], $b1 => [2, false], $b2 => [3, false], $unpaid => [null, false]])
        ->and(DB::table('orders')->where('workspace_id', $ws)->pluck('order_index', 'id')->all())->toBe($before)
        ->and(DB::affectingStatement(
            'UPDATE orders o JOIN (SELECT id, ROW_NUMBER() OVER (ORDER BY created_at, id) AS rn FROM orders WHERE workspace_id = ? AND contact_id = ? AND is_paid = 1) r ON r.id = o.id
             SET o.order_index = r.rn, o.is_first_order = (r.rn = 1) WHERE o.workspace_id = ? AND NOT (o.order_index <=> r.rn AND o.is_first_order <=> (r.rn = 1))',
            [$ws, $c, $ws]))->toBe(0);

    // Llega un pedido pagado de antes (importación tardía) y se paga el pendiente: todo se renumera.
    $early = statsOrder($ws, $c, '01E', '2026-02-01 10:00:00');
    DB::table('orders')->where('id', $unpaid)->update(['is_paid' => true, 'paid_at' => '2026-05-01 10:00:00', 'status' => 'completed']);
    statsRun($this);
    expect(statsNumbers($ws))->toBe([$a => [2, false], $b1 => [3, false], $b2 => [4, false], $unpaid => [5, false], $early => [1, true]])
        ->and((int) DB::table('contacts')->where('id', $c)->value('orders_count'))->toBe(5);
});

it('un pedido que deja de estar pagado pierde su número y los demás se corren', function () {
    $ws = $this->ws->id;
    $c = $this->contact->id;
    $a = statsOrder($ws, $c, '02A', '2026-03-01 10:00:00');
    $b = statsOrder($ws, $c, '02B', '2026-04-01 10:00:00');
    statsRun($this);
    DB::table('orders')->where('id', $a)->update(['is_paid' => false]);
    statsRun($this);
    expect(statsNumbers($ws))->toBe([$a => [null, false], $b => [1, true]])
        ->and(DB::table('contacts')->where('id', $c)->value('lifecycle_stage'))->toBe('customer');
});
