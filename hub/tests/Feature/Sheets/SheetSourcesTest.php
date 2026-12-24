<?php

use App\Domain\Capture\Models\FormSubmission;
use App\Domain\Capture\Models\LandingPage;
use App\Domain\Capture\Models\LandingSubmission;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Capture\Models\SiteForm;
use App\Domain\Commerce\Actions\FillMissingRates;
use App\Domain\Commerce\Actions\RecomputePaidOrders;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\Quiz;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Payments\Jobs\CloseAccountLinks;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Sheets\Actions\ChangeExport;
use App\Domain\Sheets\Exports\ExportScope;
use App\Domain\Sheets\Exports\ExportSubjects;
use App\Domain\Sheets\Exports\ExportSweep;
use App\Domain\Sheets\Exports\Jobs\WriteSheet;
use App\Domain\Sheets\Exports\SheetWriter;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Models\SheetRow;
use App\Domain\Sites\Sales\RecountSiteSales;
use App\Domain\Sites\Sales\SiteSales;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Sheets\Support\SheetsWorld;

require_once __DIR__.'/../Leads/LeadsHelpers.php';
require_once __DIR__.'/../Leads/Import/ImportFiles.php';
require_once __DIR__.'/../Leads/Import/ImportRuns.php';

/*
 * Lo que se guarda en cada hoja (0.90.0): lo que cambia en la app llega solo a la cola, y las cifras y las palabras son las de la app.
 */

uses(SheetsWorld::class);

beforeEach(fn () => $this->setUpSheets());

/** Un pedido guardado como lo guarda la app (con sus eventos). */
function sheetOrder(object $t, float $total, array $more = [], ?string $contactId = null): Order
{
    return $t->in(fn () => Order::query()->create($more + ['workspace_id' => $t->ws->id, 'site_id' => 'S1', 'external_id' => (string) random_int(1000, 999_999), 'number' => '1024', 'status' => 'processing', 'is_paid' => true,
        'paid_at' => now(), 'currency' => 'COP', 'total' => $total, 'total_ws' => $total, 'contact_id' => $contactId, 'created_at' => now(), 'updated_at' => now()]));
}

it('sin ninguna hoja no toca la base ni la cola: la app sigue igual que antes', function () {
    $lead = $this->lead();   // la lista de hojas del negocio (vacía) queda en caché cinco minutos
    $queries = [];
    DB::listen(function ($q) use (&$queries): void {
        $queries[] = $q->sql;
    });
    $this->changed($lead, ['stage' => 'quoted']);
    $this->changed($lead, ['stage' => 'new']);
    $visit = $this->visit($this->person('Luis', null, 'luis@example.com'));
    $this->changed($visit, ['status' => 'confirmed']);
    expect(array_filter($queries, fn (string $sql) => str_contains($sql, 'sheet_')))->toBe([])->and(DB::table('sheet_rows')->count())->toBe(0);
    Queue::assertNotPushed(WriteSheet::class);
});

it('cada dato que dice una hoja la despierta al cambiar, y lo que no dice ninguna no', function () {
    [$lead, $visit, $charge] = [$this->lead(), $this->visit($this->person('Luis', null, 'luis@example.com')), $this->charge($this->person('Zoe', null, 'zoe@example.com'))];
    $order = sheetOrder($this, 180000);
    array_map(fn (string $subject) => $this->write($this->keep($subject, days: 30)), ['leads', 'appointments', 'charges', 'contacts', 'sales']);
    $ana = Contact::withoutWorkspaceScope()->findOrFail($lead->contact_id);
    $asleep = [];
    foreach ([
        'lead' => [$lead, ['service' => 'Fachada', 'stage' => 'quoted', 'value_ws' => 300000, 'owner_id' => $this->owner->id, 'origin' => 'form', 'temperature' => 'hot', 'source' => ['channel' => 'direct'], 'next_step' => 'Llamar',
            'next_step_at' => now(), 'lost_at' => now(), 'lost_reason' => 'Precio', 'won_at' => now()]],
        'appointment' => [$visit, ['starts_at' => now()->addDays(3), 'status' => 'confirmed', 'channel' => 'page', 'price' => 95000, 'total' => 96000, 'balance_due' => 40000, 'payment_status' => 'paid']],
        'charge' => [$charge, ['concept' => 'Saldo', 'kind' => 'deposit', 'amount' => 130000, 'received_amount' => 5000, 'expires_at' => now()->addDay(), 'paid_amount' => 130000, 'paid_at' => now(), 'payment_method' => 'pse', 'provider_payment_id' => '99',
            'status' => 'paid', 'refunded_amount' => 1000]],
        'contact' => [$ana, ['first_name' => 'Anita', 'last_name' => 'Ruiz', 'phone' => '+573009998877', 'email' => 'otra@example.com', 'city' => 'Cali', 'lifecycle_stage' => 'customer', 'orders_count' => 2, 'revenue_total_ws' => 90000, 'last_order_at' => now(),
            'tags' => ['vip'], 'birthday' => '1990-05-01', 'custom_attributes' => ['talla' => 'M'], 'first_source' => ['channel' => 'direct']]],
        'order' => [$order, ['number' => '1025', 'status' => 'completed', 'paid_at' => now()->subHour(), 'currency' => 'USD', 'total' => 181000, 'total_ws' => 182000, 'refunded' => 1000, 'coupon_codes' => ['HOLA'], 'payment_method_title' => 'PSE', 'channel_last' => 'direct',
            'snapshot_hash' => 'otra']],
    ] as $record => [$model, $changes]) {
        foreach ($changes as $field => $value) {
            DB::table('sheet_rows')->update(['pending' => 0]);
            $this->changed($model, [$field => $value]);
            DB::table('sheet_rows')->where('record', $record)->where('record_id', $model->getKey())->where('pending', 1)->exists() ?: $asleep[] = $record.'.'.$field;
        }
    }
    expect($asleep)->toBe([]);

    DB::table('sheet_rows')->update(['pending' => 0]);
    $this->changed($lead, ['score' => 80]);
    $this->changed($order, ['shipping_city' => 'Cali']);
    expect(DB::table('sheet_rows')->where('pending', 1)->count())->toBe(0);
});

it('una cita movida tres veces en un minuto es una sola corrección, con su hora en la zona del negocio', function () {
    $link = $this->keep('appointments');
    $visit = $this->visit(more: ['price' => 90000]);
    $this->write($link);
    expect($this->sheet($link)[0])->toBe(['Código', 'Fecha y hora', 'Servicio', 'Cliente', 'Teléfono', 'Con quién', 'Estado'])
        ->and($this->lines($link))->toBe([['Código' => $visit->publicId(), 'Fecha y hora' => '11/02/2027 15:00', 'Servicio' => 'Limpieza facial', 'Cliente' => 'Ana María Gómez', 'Teléfono' => '+573001112233',
            'Con quién' => '', 'Estado' => 'Pendiente']]);

    $this->sheets->written = [];
    foreach ([['21:00', 'rescheduled'], ['14:00', 'rescheduled'], ['16:30', 'confirmed']] as [$hour, $status]) {
        $at = now()->addDays(3)->setTimeFromTimeString($hour);
        $this->changed($visit, ['starts_at' => $at, 'ends_at' => $at->copy()->addHour(), 'status' => $status]);
    }
    expect(DB::table('sheet_rows')->count())->toBe(1);
    $this->write($link);
    expect($this->sheets->written)->toHaveCount(1)->and($this->sheets->written[0]['changes']->rows)->toBe([])
        ->and($this->lines($link)[0])->toMatchArray(['Fecha y hora' => '13/02/2027 11:30', 'Estado' => 'Confirmada'])->and($this->sheet($link))->toHaveCount(2);
});

it('en Citas entran también las que ya estaban agendadas para después, pero no las que ya pasaron', function () {
    $next = $this->visit();
    $this->visit(more: ['starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHour(), 'created_at' => now()->subDays(5)]);
    $link = $this->write($this->keep('appointments'));
    expect(array_column($this->lines($link), 'Código'))->toBe([$next->publicId()]);
});

it('un pedido entra cuando se paga y, si se devuelve, su fila queda en cero y dice por qué', function () {
    $link = $this->keep('sales');
    $ana = $this->person();
    $order = sheetOrder($this, 180000, ['is_paid' => false, 'paid_at' => null, 'status' => 'pending'], $ana->id);
    $this->write($link);
    expect($this->lines($link))->toBe([]);

    $this->changed($order, ['is_paid' => true, 'paid_at' => now(), 'status' => 'processing']);
    $this->write($link);
    expect($this->lines($link)[0])->toMatchArray(['Código' => 'ord_'.$order->id, 'Fecha' => '10/02/2027 10:00', 'Cliente' => 'Ana María Gómez', 'Valor' => '180000', 'Estado' => 'Procesando']);

    // Devolvieron una parte: la venta sigue contando como en Resultados.
    $this->changed($order, ['refunded' => 50000]);
    $this->write($link);
    expect($this->lines($link)[0]['Valor'])->toBe('180000');

    $this->changed($order, ['is_paid' => false, 'refunded' => 180000, 'status' => 'refunded']);
    $this->write($link);
    expect($this->lines($link))->toHaveCount(1)->and($this->lines($link)[0])->toMatchArray(['Valor' => '0', 'Estado' => 'Reembolsado', 'Fecha' => '10/02/2027 10:00']);
});

it('si editan el pedido en la tienda cambia lo que compró aunque valga lo mismo, y si lo borran queda en cero y lo dice', function () {
    $order = sheetOrder($this, 180000);
    $item = ['workspace_id' => $this->ws->id, 'order_id' => $order->id, 'external_product_id' => '7', 'qty' => 2, 'unit_price' => 90000, 'line_total' => 180000];
    DB::table('order_items')->insert(['id' => (string) Str::ulid(), 'name' => 'Vinilo blanco'] + $item);
    $link = $this->write($this->keep('sales', days: 30));
    expect($this->lines($link)[0]['Qué compró'])->toBe('2 × Vinilo blanco');

    $this->in(fn () => DB::transaction(function () use ($order, $item): void {
        Order::query()->findOrFail($order->id)->forceFill(['snapshot_hash' => md5('otra foto')])->save();
        DB::table('order_items')->where('order_id', $order->id)->delete();
        DB::table('order_items')->insert(['id' => (string) Str::ulid(), 'name' => 'Vinilo hueso'] + $item);
    }));
    $this->write($link);
    expect($this->lines($link)[0]['Qué compró'])->toBe('2 × Vinilo hueso');

    $this->changed($order, ['status' => 'trash', 'is_paid' => false]);
    $this->write($link);
    expect($this->lines($link)[0])->toMatchArray(['Valor' => '0', 'Estado' => 'Borrado en la tienda']);
});

it('si cambia qué pedidos cuentan como venta, la hoja lo sigue sin esperar a la noche', function () {
    [$site] = $this->connectedSite($this->ws);
    $paid = sheetOrder($this, 180000, ['site_id' => $site->id]);
    $waiting = sheetOrder($this, 90000, ['site_id' => $site->id, 'status' => 'empacado', 'is_paid' => false, 'paid_at' => null, 'created_at' => now()->subDays(20)]);
    $link = $this->write($this->keep('sales', days: 90));
    expect(array_column($this->lines($link), 'Código'))->toBe(['ord_'.$paid->id]);

    // El negocio dice que «empacado» ya es una venta: entra también la de hace veinte días.
    $before = $site->effectiveSettings();
    $site->forceFill(['settings' => ['paid_statuses' => ['processing', 'empacado']]])->save();
    $this->in(fn () => app(RecomputePaidOrders::class)->handle($this->ws, $site, $before));
    $this->write($link);
    expect(collect($this->lines($link))->pluck('Valor', 'Código')->all())->toBe(['ord_'.$paid->id => '180000', 'ord_'.$waiting->id => '90000']);

    // Quitó esa tienda y dijo que sus ventas no cuentan.
    $site->forceFill(['sales_excluded' => SiteSales::ALL])->save();
    $this->in(fn () => (new RecountSiteSales($this->ws->id, $site->id))->handle());
    $this->write($link);
    expect(array_column($this->lines($link), 'Valor'))->toBe(['0', '0'])->and(array_unique(array_column($this->lines($link), 'Estado')))->toBe(['No cuenta en tus ventas']);
});

it('lo que cambia a muchos a la vez también llega sin esperar a la noche', function () {
    [$ana, $luis] = [$this->person(), $this->person('Luis', null, 'luis@example.com')];
    $order = sheetOrder($this, 25, ['currency' => 'USD', 'total_ws' => null], $luis->id);
    $this->lead(['stage' => 'won', 'won_at' => now(), 'won_order_id' => $order->id, 'value_ws' => null], $luis);
    $charge = $this->charge($ana);
    [$people, $charges, $leads] = [$this->keep('contacts', ['name', 'tags'], 30), $this->keep('charges', ['name', 'status'], 30), $this->keep('leads', ['name', 'value'], 30)];
    array_map($this->write(...), [$people, $charges, $leads]);
    $pending = fn (SheetLink $link): int => DB::table('sheet_rows')->where('link_id', $link->id)->where('pending', 1)->count();
    expect([$pending($people), $pending($charges), $pending($leads)])->toBe([0, 0, 0]);
    Queue::fake([WriteSheet::class, CloseAccountLinks::class]);
    $this->actingAs($this->owner);

    // Una etiqueta a los que eligió en la lista: se corrigen esos, y nadie más.
    $this->postJson("{$this->api}/contacts/tags", ['ids' => [$ana->publicId()], 'add' => ['Feria 2027']])->assertOk()->assertJsonPath('changed', 1);
    expect($pending($people))->toBe(1);
    $this->write($people);
    expect(array_column($this->lines($people), 'Etiquetas', 'Nombre'))->toBe(['Ana María Gómez' => 'Feria 2027', 'Luis' => '']);

    // Quitar la cuenta de cobros anula los que seguían pendientes.
    $account = $this->in(fn () => PaymentAccount::query()->findOrFail($charge->payment_account_id)->publicId());
    $this->deleteJson("{$this->api}/payments/accounts/{$account}")->assertOk();
    $this->write($charges);
    expect(array_column($this->lines($charges), 'Estado'))->toBe(['Anulado']);

    // Llegó la tasa que faltaba: quien compró en dólares ya tiene un valor en pesos.
    DB::table('fx_rate_overrides')->insert(['currency' => 'COP', 'rate' => 4000, 'effective_from' => '2026-09-01', 'created_at' => now(), 'updated_at' => now()]);
    $this->in(fn () => app(FillMissingRates::class)->handle($this->ws));
    $this->write($leads);
    expect(array_column($this->lines($leads), 'Valor'))->toBe(['100000']);
});

it('en Ventas, cada peso cuenta una vez: el pedido, el cliente que ganó el equipo y el cobro por enlace', function () {
    $link = $this->keep('sales', days: 30);
    [$won, $paid] = [$this->lead(['value_ws' => 900000, 'service' => 'Fachada']), $this->lead(['value_ws' => 500000], $this->person('Luis', null, 'luis@example.com'))];
    $part = $this->charge($this->person('Zoe', null, 'zoe@example.com'), ['amount' => 120000, 'status' => 'paid', 'paid_at' => now(), 'paid_amount' => 120000, 'counts_in' => 'charge']);
    $order = sheetOrder($this, 180000);
    $this->changed($won, ['stage' => 'won', 'won_at' => now()]);
    $this->changed($paid, ['stage' => 'won', 'won_at' => now(), 'won_order_id' => $order->id]);   // esta venta es la del pedido
    $this->write($link);

    $lines = collect($this->lines($link))->keyBy('Código');
    expect($lines->keys()->sort()->values()->all())->toBe(collect([$won->publicId(), $part->publicId(), 'ord_'.$order->id])->sort()->values()->all())
        ->and($lines[$won->publicId()])->toMatchArray(['Valor' => '900000', 'Estado' => 'Ganado', 'Qué compró' => 'Fachada', 'De dónde llegó' => 'WhatsApp'])
        ->and($lines[$part->publicId()])->toMatchArray(['Valor' => '120000', 'Estado' => 'Pagado', 'Qué compró' => 'Anticipo de obra'])
        ->and($lines->sum(fn (array $l) => (int) $l['Valor']))->toBe(1_200_000);

    // Se reabrió: la fila se queda, en cero.
    $this->changed($won, ['stage' => 'quoted', 'won_at' => null, 'last_win' => ['at' => now()->toIso8601String()]]);
    $this->write($link);
    expect(collect($this->lines($link))->keyBy('Código')[$won->publicId()])->toMatchArray(['Valor' => '0', 'Estado' => 'Se volvió a abrir']);
});

it('con ventas en otra moneda dice cuánto valen en la del negocio, cuánto se cobró y en qué moneda', function () {
    $link = $this->keep('sales');
    sheetOrder($this, 50, ['currency' => 'USD', 'total_ws' => 205000]);
    $link = $this->in(function () use ($link) {
        $link->delete();

        return $this->keep('sales', days: 30);
    });
    $this->write($link);
    expect($this->lines($link)[0])->toMatchArray(['Valor en COP' => '205000', 'Cobrado en su moneda' => '50', 'Moneda' => 'USD']);

    // Un negocio en México guarda en pesos mexicanos, con dos decimales.
    $mx = $this->workspaceFor($this->owner, 'Estética Roma');
    $mx->forceFill(['currency' => 'MXN', 'timezone' => 'America/Mexico_City'])->save();
    $columns = $this->in(fn () => ExportSubjects::source('sales')->columns(new ExportScope($mx, 'sales', now()->toImmutable())), $mx);
    $value = collect($columns)->firstWhere('key', 'value');
    expect([$value->title, $value->kind, $value->decimals])->toBe(['Valor', 'money', 2]);
});

it('un cobro por enlace se agrega al mandarlo y se corrige al pagarse, vencer o anularse', function () {
    $link = $this->keep('charges');
    $charge = $this->charge();
    $this->write($link);
    expect($this->lines($link)[0])->toMatchArray(['Código' => $charge->publicId(), 'Cliente' => 'Ana María Gómez', 'Concepto' => 'Anticipo de obra', 'Valor' => '120000', 'Estado' => 'Pendiente', 'Pagado el' => '']);
    $this->changed($charge, ['status' => 'paid', 'paid_at' => now()->addMinutes(5), 'paid_amount' => 120000, 'counts_in' => 'charge']);
    $this->write($link);
    expect($this->lines($link))->toHaveCount(1)->and($this->lines($link)[0])->toMatchArray(['Estado' => 'Pagado', 'Pagado el' => '10/02/2027 10:05']);
});

it('un cliente nuevo entra una vez, y si cambia su nombre o su teléfono se corrige en todas sus filas', function () {
    [$people, $leads] = [$this->keep('contacts', ['name', 'phone', 'email']), $this->keep('leads', ['name', 'phone', 'stage'])];
    $ana = $this->person();
    $this->lead(contact: $ana);
    array_map(fn (SheetLink $l) => $this->write($l), [$people, $leads]);
    expect($this->lines($people))->toBe([['Código' => $ana->publicId(), 'Nombre' => 'Ana María Gómez', 'Teléfono' => '+573001112233', 'Correo' => 'ana@example.com']]);

    $this->changed($ana, ['last_name' => 'María Gómez Restrepo', 'phone' => '+573009998877']);
    array_map(fn (SheetLink $l) => $this->write($l), [$people, $leads]);
    expect($this->lines($people)[0])->toMatchArray(['Nombre' => 'Ana María Gómez Restrepo', 'Teléfono' => '+573009998877'])
        ->and($this->lines($leads)[0])->toMatchArray(['Nombre' => 'Ana María Gómez Restrepo', 'Teléfono' => '+573009998877'])->and($this->lines($people))->toHaveCount(1);
});

it('las respuestas de un formulario del sitio van con cada pregunta en su columna, y solo las de ese formulario', function () {
    [$form, $other] = $this->in(fn () => array_map(fn (string $id) => SiteForm::query()->create(['workspace_id' => $this->ws->id, 'site_id' => strtoupper((string) Str::ulid()), 'form_plugin' => 'wpforms', 'form_id' => $id, 'name' => 'Cotiza tu proyecto',
        'questions' => [['key' => 'metros', 'label' => '¿Cuántos metros son?'], ['key' => 'cuando', 'label' => '¿Para cuándo?']]]), ['12', '13']));
    $link = $this->keep('form', options: ['form' => 'site', 'form_id' => $form->id]);
    $ana = $this->person();
    $answer = fn (SiteForm $f, string $says) => $this->in(fn () => FormSubmission::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $f->site_id, 'contact_id' => $ana->id, 'event_id' => (string) Str::uuid(), 'form_plugin' => 'wpforms',
        'form_id' => $f->form_id, 'form_name' => $f->name, 'page_path' => '/cotiza', 'data' => [['key' => 'metros', 'question' => '¿Cuántos metros son?', 'answer' => $says]], 'created_at' => now()]));
    $mine = $answer($form, '120 m²');
    $answer($other, '80 m²');
    $this->write($link);
    expect($this->lines($link))->toBe([['Código' => $mine->publicId(), 'Llegó el' => '10/02/2027 10:00', 'Nombre' => 'Ana María Gómez', 'Teléfono' => '+573001112233', 'Correo' => 'ana@example.com', '¿Cuántos metros son?' => '120 m²',
        '¿Para cuándo?' => '']])->and($link->refresh()->file_name)->toBe('Pinturas La 14 · Cotiza tu proyecto');
});

it('una pregunta que nadie había respondido agrega su columna al final, y la que la persona dejó por fuera no vuelve sola', function () {
    // De un formulario del sitio solo se conocen las preguntas que ya respondió alguien.
    $q = fn (string ...$keys): array => array_map(fn (string $k): array => ['key' => $k, 'label' => ['metros' => '¿Cuántos metros son?', 'cuando' => '¿Para cuándo?', 'notas' => 'Notas'][$k]], $keys);
    $form = $this->in(fn () => SiteForm::query()->create(['workspace_id' => $this->ws->id, 'site_id' => strtoupper((string) Str::ulid()), 'form_plugin' => 'wpforms', 'form_id' => '12', 'name' => 'Cotiza', 'questions' => $q('metros', 'cuando')]));
    $link = $this->keep('form', ['name', 'q:metros'], options: ['form' => 'site', 'form_id' => $form->id]);
    $answer = fn (string $name, array $said) => $this->in(fn () => FormSubmission::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $form->site_id, 'contact_id' => $this->person($name, null, Str::slug($name).'@example.com')->id,
        'event_id' => (string) Str::uuid(), 'form_plugin' => 'wpforms', 'form_id' => '12', 'form_name' => 'Cotiza', 'page_path' => '/cotiza', 'created_at' => now(),
        'data' => array_map(fn (string $k, string $v): array => ['key' => $k, 'question' => $k, 'answer' => $v], array_keys($said), $said)]));
    $answer('Ana', ['metros' => '120', 'cuando' => 'Enero']);
    $this->write($link);
    // La persona agregó una columna suya que se llama igual que la pregunta que falta por conocer.
    $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => array_map(fn (array $r, int $i): array => [...$r, $i === 0 ? 'Notas' : 'llamar'], $rows, array_keys($rows)));

    $this->in(fn () => $form->update(['questions' => $q('metros', 'cuando', 'notas')]));
    $answer('Luis', ['metros' => '80', 'notas' => 'Tiene humedad']);
    $this->write($link);
    expect(array_map(fn (array $r): array => array_slice(array_pad($r, 5, ''), 1), $this->sheet($link)))->toBe([
        ['Nombre', '¿Cuántos metros son?', 'Notas', 'Notas 2'], ['Ana', '120', 'llamar', ''], ['Luis', '80', '', 'Tiene humedad'],
    ]);

    // A las de antes no les falta nada: el repaso de la noche no las vuelve a escribir por la columna nueva.
    $this->in(fn () => (new WriteSheet($link->id, $this->ws->id, true))->handle(app(SheetWriter::class), app(ExportSweep::class)));
    expect(SheetRow::withoutWorkspaceScope()->where('pending', true)->count())->toBe(0)->and($this->sheets->written)->toHaveCount(2);

    // Ya la conoce: la siguiente no vuelve a mirar la hoja entera, y la que se quita tampoco vuelve.
    $this->sheets->calls = [];
    $answer('Zoe', ['notas' => 'Urgente', 'cuando' => 'Hoy']);
    $this->write($link);
    expect(array_column($this->sheets->calls, 0))->toBe(['glance', 'change', 'glance']);
    $this->in(fn () => app(ChangeExport::class)->columns($link->refresh(), ['name', 'q:metros']));
    $answer('Eva', ['metros' => '60', 'notas' => 'No contesta']);
    $this->write($link);
    expect($this->sheet($link)[4])->toBe([$this->sheet($link)[4][0], 'Eva', '60']);
});

it('también las de una página de captura, una ventana y un formulario de anuncios', function () {
    $ana = $this->person();
    [$page, $widget, $source] = $this->in(function (): array {
        $page = LandingPage::query()->create(['workspace_id' => $this->ws->id, 'slug' => 'pinta-tu-casa', 'name' => 'Pinta tu casa', 'status' => 'published', 'fields' => [['key' => 'name', 'label' => 'Tu nombre', 'type' => 'text'],
            ['key' => 'barrio', 'label' => '¿En qué barrio?', 'type' => 'text']]]);
        $widget = OnsiteWidget::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Encuentra tu color', 'kind' => 'quiz', 'status' => 'active']);
        Quiz::query()->create(['widget_id' => $widget->id, 'questions' => [['id' => 'tono', 'text' => '¿Qué tono buscas?', 'options' => [['key' => 'c', 'label' => 'Cálido']]]], 'outcomes' => []]);
        $source = LeadAdSource::query()->create(['workspace_id' => $this->ws->id, 'platform' => 'meta', 'external_id' => '55', 'name' => 'Pinturas en Facebook', 'status' => 'active', 'settings' => ['forms' => ['987' => ['name' => 'Cotiza ya']]]]);

        return [$page, $widget, $source];
    });
    $row = fn (array $more = []) => ['workspace_id' => $this->ws->id, 'source_id' => $source->id, 'platform' => 'meta', 'external_id' => (string) random_int(1, 1e9), 'form_id' => '987', 'contact_id' => $ana->id, 'status' => 'processed', 'received_at' => now(),
        'data' => ['answers' => ['presupuesto' => 'Más de 5 millones', 'email' => 'ana@example.com'], 'labels' => ['presupuesto' => '¿Cuál es tu presupuesto?'], 'campaign_name' => 'Febrero']] + $more;
    $this->in(fn () => LeadAdLead::query()->create($row()));   // las preguntas salen de lo que ya respondieron
    $links = [
        'landing' => $this->keep('form', options: ['form' => 'landing', 'form_id' => $page->id]),
        'widget' => $this->keep('form', options: ['form' => 'widget', 'form_id' => $widget->id]),
        'ad' => $this->keep('form', options: ['form' => 'ad', 'form_id' => $source->id, 'form_key' => '987']),
    ];
    $this->travel(1)->minutes();
    $this->in(function () use ($page, $widget, $ana, $row): void {
        LandingSubmission::query()->create(['workspace_id' => $this->ws->id, 'page_id' => $page->id, 'contact_id' => $ana->id, 'via' => 'form', 'data' => ['name' => 'Ana', 'barrio' => 'Chapinero'], 'was_known' => false, 'created_at' => now()]);
        WidgetCapture::query()->create(['workspace_id' => $this->ws->id, 'widget_id' => $widget->id, 'contact_id' => $ana->id, 'answers' => ['tono' => 'c'], 'was_known' => false, 'captured_at' => now()]);
        LeadAdLead::query()->create($row(['status' => 'processed']));
        LeadAdLead::query()->create(['is_test' => true] + $row());
        LeadAdLead::query()->create(['form_id' => '111'] + $row());
    });
    array_map(fn (SheetLink $l) => $this->write($l), $links);
    expect($this->lines($links['landing']))->toHaveCount(1)->and($this->lines($links['landing'])[0])->toMatchArray(['Nombre' => 'Ana María Gómez', '¿En qué barrio?' => 'Chapinero'])
        ->and($this->lines($links['widget']))->toHaveCount(1)->and($this->lines($links['widget'])[0])->toMatchArray(['¿Qué tono buscas?' => 'Cálido'])
        ->and($this->lines($links['ad']))->toHaveCount(2)->and($this->lines($links['ad'])[1])->toMatchArray(['¿Cuál es tu presupuesto?' => 'Más de 5 millones', 'Campaña' => 'Febrero'])
        ->and($links['ad']->file_name)->toBe('Pinturas La 14 · Cotiza ya');
});

it('si cambia el nombre de una etapa, todas las filas lo dicen', function () {
    $this->lead();
    $link = $this->write($this->keep(columns: ['name', 'stage'], days: 30));
    $this->in(function (): void {
        $pipeline = $this->pipeline();
        $stages = $pipeline->stages;
        $stages[0]['label'] = 'Por atender';
        $pipeline->forceFill(['stages' => $stages])->save();
    });
    $this->write($link);
    expect($this->lines($link)[0]['Etapa'])->toBe('Por atender');
});

it('el repaso de la noche encuentra lo que cambió sin avisar, y si todo coincide solo mira si el archivo sigue ahí', function () {
    [$ana, $luis] = [$this->lead(['owner_id' => $this->owner->id]), $this->lead(contact: $this->person('Luis', null, 'luis@example.com'))];
    $link = $this->write($this->keep(columns: ['name', 'stage', 'owner'], days: 30));
    $sweep = function () use ($link): void {
        $this->artisan('igr:sheets:write', ['--sweep' => true])->assertSuccessful();
        Queue::assertPushed(WriteSheet::class, fn (WriteSheet $job) => $job->sweep && $job->linkId === $link->id);
        app()->call([new WriteSheet($link->id, $this->ws->id, true), 'handle']);
    };
    $this->sheets->calls = [];
    $this->in($sweep);
    expect($this->sheets->calls)->toBe([['open', $link->file_id]])->and($link->refresh()->swept_at)->not->toBeNull();

    // Por fuera de los eventos: cambió el nombre de alguien del equipo, borraron un registro y entró otro.
    $this->owner->forceFill(['name' => 'Laura Restrepo'])->save();
    DB::table('leads')->where('id', $luis->id)->delete();
    $zoe = $this->person('Zoe', null, 'zoe@example.com');
    DB::table('leads')->insert(['id' => $id = strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'pipeline_id' => $ana->pipeline_id, 'contact_id' => $zoe->id, 'stage' => 'new', 'created_at' => now(), 'updated_at' => now()]);
    $this->in($sweep);
    $lines = collect($this->lines($link))->keyBy('Código');
    expect($lines[$ana->publicId()]['Responsable'])->toBe('Laura Restrepo')->and($lines[$luis->publicId()]['Nombre'])->toBe('Se borró en la app')->and($lines['ld_'.$id]['Nombre'])->toBe('Zoe')->and($lines)->toHaveCount(3);
});

it('una vez al día se sabe si la hoja cambió de nombre o ya no está, aunque no haya nada que escribir', function () {
    $this->lead();
    $link = $this->write($this->keep(days: 30));
    $sweep = fn () => $this->in(fn () => app()->call([new WriteSheet($link->id, $this->ws->id, true), 'handle']));
    $this->sheets->renameFile($link->file_id, 'Clientes de 2027');
    $this->sheets->renameTab($link->file_id, 'Clientes interesados', 'Febrero');
    $sweep();
    expect($link->refresh())->toMatchArray(['file_name' => 'Clientes de 2027', 'tab_name' => 'Febrero', 'status' => 'on']);

    // Ocultó la pestaña con los datos porque arma su resumen en otra: sigue ahí y se sigue llenando.
    $this->sheets->hideTab($link->file_id, 'Febrero');
    $sweep();
    expect($link->refresh())->toMatchArray(['tab_name' => 'Febrero', 'status' => 'on', 'problem' => null]);

    // Google no contesta: no es un problema de la hoja, mañana se vuelve a mirar.
    $this->sheets->fail('busy');
    $sweep();
    expect($link->refresh())->toMatchArray(['status' => 'on', 'problem' => null]);

    $this->sheets->removeTab($link->file_id, 'Febrero');
    $sweep();
    expect($link->refresh())->toMatchArray(['status' => 'broken', 'problem' => 'tab']);
});

it('cada minuto reparte por turnos: un negocio con muchas hojas pendientes no deja a los demás sin cupo', function () {
    $links = [];
    foreach (range(1, 3) as $i) {
        $links[] = $this->write($this->keep(columns: ['name'], days: 0));
    }
    $other = $this->workspaceFor($this->owner, 'Estética Roma');
    $this->sheets->connect($other->id);
    $theirs = $this->write($this->keep(ws: $other));
    $order = function (): array {
        Queue::fake([WriteSheet::class]);
        $this->artisan('igr:sheets:write')->assertSuccessful();

        return Queue::pushed(WriteSheet::class)->pluck('workspaceIdValue')->all();
    };
    expect($order())->toBe([]);   // sin nada pendiente, ni un trabajo

    $this->lead();
    $this->lead(contact: $this->person('Zoe', null, 'zoe@example.com', ws: $other), ws: $other);
    $ids = $order();
    expect($ids)->toHaveCount(4)->and(array_unique(array_slice($ids, 0, 2)))->toHaveCount(2);

    // Una que espera a Google, una rota sin permiso y un negocio cerrado no salen; una en pausa solo si hay que vaciar una fila.
    DB::table('sheet_links')->where('id', $links[0]->id)->update(['next_at' => now()->addMinutes(3)]);
    DB::table('sheet_links')->where('id', $links[1]->id)->update(['status' => 'broken', 'problem' => 'auth']);
    DB::table('sheet_links')->where('id', $links[2]->id)->update(['status' => 'off']);
    $other->forceFill(['status' => WorkspaceClosure::STATUS])->save();
    expect($order())->toBe([]);
    DB::table('sheet_rows')->where('link_id', $links[2]->id)->update(['erase' => 'deleted']);
    expect($order())->toBe([$this->ws->id]);
    unset($theirs);
});

it('un negocio cerrado o borrado no deja filas pendientes de nadie más', function () {
    $this->lead();
    $link = $this->write($this->keep(days: 30));
    $other = $this->workspaceFor($this->owner, 'Estética Roma');
    $this->sheets->connect($other->id);
    $this->lead(contact: $this->person('Zoe', null, 'zoe@example.com', ws: $other), ws: $other);
    $theirs = $this->write($this->keep(days: 30, ws: $other));
    $this->changed($this->in(fn () => $this->lead(contact: $this->person('Luis', null, 'l@example.com'))), ['stage' => 'quoted']);
    expect(SheetRow::withoutWorkspaceScope()->where('link_id', $theirs->id)->where('pending', true)->count())->toBe(0)
        ->and(SheetRow::withoutWorkspaceScope()->where('link_id', $link->id)->where('pending', true)->count())->toBe(1);
});

it('lo que vino en el embudo de otro programa está entre los interesados, y lo que se vendió antes de llegar no suma en las ventas', function () {
    [$people, $sales] = [$this->keep('leads', ['name', 'status', 'lost_reason'], 90), $this->keep('sales', ['name', 'value'], 90)];
    $brought = fn (string $name, string $phone, array $attrs) => $this->in(function () use ($name, $phone, $attrs): void {
        $lead = $this->lead($attrs + ['origin' => 'import'], $this->person($name, $phone, null));
        $lead->forceFill(['created_at' => now()->subDays(20), 'imported_at' => now()])->saveQuietly();
    });
    $brought('Marta León', '+573001110001', ['stage' => 'won', 'won_at' => now()->subDays(5)]);
    $brought('Luis Peña', '+573001110002', ['stage' => 'lost', 'lost_at' => now()->subDays(5), 'lost_reason_key' => 'price', 'lost_reason' => 'Muy caro para el tamaño']);
    $this->lead(['stage' => 'won', 'won_at' => now(), 'value_ws' => 90000], $this->person('Rosa Gil', '+573001110003', null));

    expect(array_map(fn (array $line) => array_diff_key($line, ['Código' => '']), $this->lines($this->write($people))))->toBe([
        ['Nombre' => 'Marta León', 'Estado' => 'Ganado', 'Motivo de pérdida' => ''], ['Nombre' => 'Luis Peña', 'Estado' => 'Perdido', 'Motivo de pérdida' => 'Es caro · Muy caro para el tamaño'],
        ['Nombre' => 'Rosa Gil', 'Estado' => 'Ganado', 'Motivo de pérdida' => ''],
    ])->and(array_column($this->lines($this->write($sales)), 'Cliente'))->toBe(['Rosa Gil']);
});

it('estar en una hoja no impide deshacer un embudo traído: quita a esas personas y su fila queda vacía', function () {
    [$people, $leads] = [$this->keep('contacts', ['name', 'phone'], 30), $this->keep('leads', ['name', 'stage'], 30)];
    $rows = array_map(fn (int $i) => ['Nombre' => 'Persona Número '.$i, 'Celular' => '301000000'.$i, 'Producto' => 'Reja', 'Etapa' => 'Cotizado', 'Fecha' => '01/02/2027'], [1, 2]);
    $import = importBring($this, importDraft($this, $rows));
    expect($import->totals)->toMatchArray(['open' => 2])->and(array_column($this->lines($this->write($people)), 'Nombre'))->toBe(['Persona Número 1', 'Persona Número 2'])
        ->and(array_column($this->lines($this->write($leads)), 'Nombre'))->toBe(['Persona Número 1', 'Persona Número 2']);

    $import = importUndo($this, $import);
    expect($import->undo)->toMatchArray(['leads' => 2, 'kept_leads' => 0, 'people' => 2, 'kept_people' => 0])->and($this->in(fn () => Contact::query()->count()))->toBe(0);
    foreach ([$people, $leads] as $link) {
        expect(implode(' ', array_merge(...array_map(array_values(...), $this->lines($this->write($link))))))->not->toContain('Persona Número')->not->toContain('3010000');
    }
});
