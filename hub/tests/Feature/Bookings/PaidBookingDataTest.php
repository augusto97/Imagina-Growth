<?php

use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Privacy\Support\ContactDataPdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__.'/PaidBookingFixtures.php';
require_once __DIR__.'/../Inbox/ChatTaskFixtures.php';

/*
 * Lo que rodea a una hora apartada (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.3, §7.3 y §14): Wompi, quién no la cuenta
 * como cita, exportar y borrar los datos de la persona y lo que se borra solo.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class]);
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    $this->ws = $this->workspaceFor($this->userWith2fa());
    $this->connectedSite($this->ws);
    $this->mailer = FakeMessageDispatcher::install();
    $this->chat = paidMessages();
    bookingHours($this->ws, start: '09:00', end: '17:00');
    $this->ana = bookingContact($this->ws);
    $this->luis = bookingContact($this->ws, ['first_name' => 'Luis', 'last_name' => 'Mora', 'email' => 'luis@example.com', 'phone' => '+573007654321']);
    $this->at = CarbonImmutable::parse('2027-01-05 15:00', 'America/Bogota');
});

it('con Wompi: el enlace vuelve a la página de la cita y un PSE en proceso guarda la hora hasta que lo aprueban', function () {
    $this->tx = [];
    $this->calls = [];
    // Un Wompi de mentiras: crea el enlace y busca sus transacciones por estado.
    Http::fake(function (HttpRequest $r) {
        if (! str_starts_with($r->url(), 'https://production.wompi.co/v1/')) {
            return str_contains($r->url(), 'clickhouse') || ! str_starts_with($r->url(), 'https://') ? null : Http::response([], 404);
        }
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $this->calls[] = ['method' => $r->method(), 'path' => (string) parse_url($r->url(), PHP_URL_PATH), 'body' => $r->data()];

        return match (true) {
            $r->method() === 'POST' => Http::response(['data' => ['id' => 'WLnk1']], 201),
            $r->method() === 'PATCH' => Http::response(['data' => ['id' => 'WLnk1', 'active' => false]]),
            default => Http::response(['data' => array_values(array_filter($this->tx, fn (array $t) => $t['status'] === ($query['status'] ?? '')))]),
        };
    });
    $this->ws->forceFill(['currency' => 'COP', 'timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    bookingIn($this->ws, fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'wompi', 'name' => 'Pinturas La 14', 'mode' => 'production', 'currency' => 'COP', 'country' => 'CO',
        'is_default' => true, 'status' => 'active', 'external_id' => '4321', 'config' => ['public_key' => 'pub_prod_de_prueba', 'private_key' => 'prv_prod_de_prueba', 'events_secret' => 'prod_events_de_prueba']]));
    $this->service = bookingService($this->ws, ['name' => 'Soporte por horas', 'slug' => 'soporte-por-horas', 'location' => 'online', 'payment_mode' => 'before', 'hold_minutes' => 30]);
    config(['app.url' => 'https://go.test']);

    $held = paidBook($this, $this->ana, $this->at);
    expect($held->link->url)->toBe('https://checkout.wompi.co/l/WLnk1')->and($this->calls[0]['body'])->toMatchArray(['single_use' => true, 'amount_in_cents' => 8000000, 'expires_at' => $held->hold->pay_until->utc()->format('Y-m-d\TH:i:s\Z')])
        ->and($this->calls[0]['body']['redirect_url'])->toStartWith('https://')->toEndWith('/cita/'.$held->hold->manage_token);

    // El de otro enlace no cuenta; el de este, en proceso, le da 30 minutos más.
    $this->tx = [['id' => 'tx-0', 'status' => 'APPROVED', 'amount_in_cents' => 8000000, 'currency' => 'COP', 'payment_link_id' => 'otro'],
        ['id' => 'tx-1', 'status' => 'PENDING', 'amount_in_cents' => 8000000, 'currency' => 'COP', 'payment_method_type' => 'PSE', 'payment_link_id' => 'WLnk1']];
    $this->travelTo($held->hold->held_until->toImmutable()->subSeconds(30));
    paidMinute($this);
    expect(paidHoldOf($this, $held->hold->id)->extended_at)->not->toBeNull()->and(paidAppointments($this))->toBe([]);

    $this->tx[1] = ['status' => 'APPROVED', 'finalized_at' => now()->toIso8601ZuluString()] + $this->tx[1];
    $this->travelTo(paidHoldOf($this, $held->hold->id)->held_until->toImmutable()->addMinute());
    paidMinute($this);
    expect(paidAppointments($this))->toHaveCount(1)->and(paidAppointments($this)[0]->status)->toBe('confirmed')->and($held->link->refresh()->only(['status', 'payment_method']))->toBe(['status' => 'paid', 'payment_method' => 'PSE']);
});

it('ninguna lectura de citas, grupos ni automatizaciones mira las horas apartadas', function () {
    // Las doce de §6.3 cuentan `appointments` sin mirar el estado: por eso lo apartado vive aparte.
    $readers = ['ActivityMetrics', 'ServicesKpis', 'ServicesResults', 'OnboardingState', 'ClassificationContext', 'SegmentCompiler', 'ContactServicesController', 'FollowUpPlan', 'HomeConversations', 'SectionSummary', 'ScoreConversation'];
    $seen = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        $name = $file->getBasename('.php');
        $path = str_replace(app_path().'/', '', $file->getPathname());
        $flows = str_starts_with($path, 'Domain/Flows/') || str_starts_with($path, 'Domain/Segments/');
        // El seguimiento sí la mira, y a propósito: no le insiste a quien tiene una hora esperando el pago.
        if ((in_array($name, $readers, true) || $flows) && $name !== 'FollowUpPlan' && preg_match('/BookingHold|booking_holds/', (string) file_get_contents($file->getPathname())) === 1) {
            $seen[] = $path;
        }
        $readers = array_values(array_diff($readers, [$name]));
    }
    expect($seen)->toBe([])->and($readers)->toBe([]);

    paidSetup($this);
    $before = $this->actingAs($this->ws->users()->firstOrFail())->getJson("/api/w/{$this->ws->publicId()}/bookings/metrics")->assertOk()->json();
    paidBook($this, $this->ana, $this->at);
    expect($this->getJson("/api/w/{$this->ws->publicId()}/bookings/metrics")->assertOk()->json())->toBe($before);
});

it('exporta y borra con la persona sus horas apartadas, lo que respondió y sus enlaces, sin tocar a otros', function () {
    paidSetup($this);
    $answers = [['id' => 'q1', 'label' => 'Sitio web', 'value' => 'pinturasla14.co']];
    bookingHold($this->ws, $this->ana, $this->service, ['status' => 'expired', 'answers' => $answers]);
    bookingHold($this->ws, $this->luis, $this->service, ['starts_at' => $this->at->utc()]);
    chatTaskRunning($this->ws, paidChat($this, $this->ana), ['kind' => 'questions', 'status' => 'done', 'active_conversation_id' => null, 'ended_at' => now(),
        'data' => ['name' => 'Datos para soporte', 'questions' => [['id' => 'q1', 'text' => '¿Qué necesitas?']], 'answers' => ['q1' => 'Cambiar el banner']]]);
    [, $token] = bookingAccessLink($this->ws, $this->ana);
    bookingAccessLink($this->ws, $this->luis);

    $data = bookingIn($this->ws, fn () => app(ExportContactData::class)->handle($this->ws, $this->ana));
    expect($data['held_times'])->toHaveCount(1)->and($data['held_times'][0])->toMatchArray(['service' => 'Soporte por horas', 'status' => 'expired', 'price' => '80000.00'])
        ->and($data['chat_questions'][0])->toMatchArray(['name' => 'Datos para soporte', 'answers' => ['¿Qué necesitas?' => 'Cambiar el banner']])
        ->and($data['personal_booking_links'])->toHaveCount(1)->and((string) json_encode($data))->not->toContain($token)->not->toContain(hash('sha256', $token));
    $sections = collect(bookingIn($this->ws, fn () => ContactDataPdf::view($this->ws, $data))['sections'])->keyBy('title');
    expect((string) json_encode($sections, JSON_UNESCAPED_UNICODE))->toContain('Horas que apartaste sin confirmar')->toContain('pinturasla14.co')->toContain('Cambiar el banner');

    bookingIn($this->ws, fn () => app(DeleteContactData::class)->handle($this->ws, $this->ana));
    expect(DB::table('booking_holds')->pluck('contact_id')->all())->toBe([$this->luis->id])->and(DB::table('booking_access_links')->pluck('contact_id')->all())->toBe([$this->luis->id])
        ->and(DB::table('chat_tasks')->count())->toBe(0);
});

it('se borran solos los enlaces personales vencidos hace 90 días y lo que respondió en una acción que terminó hace 90', function () {
    paidSetup($this);
    [$old] = bookingAccessLink($this->ws, $this->ana, ['expires_at' => now()->subDays(91)]);
    [$recent] = bookingAccessLink($this->ws, $this->ana, ['expires_at' => now()->subDays(80)]);
    $task = fn (string $end, $contact) => chatTaskRunning($this->ws, paidChat($this, $contact), ['kind' => 'questions', 'status' => 'done', 'active_conversation_id' => null, 'ended_at' => $end, 'data' => ['answers' => ['q1' => 'x']]]);
    $gone = $task(now()->subDays(91)->toDateTimeString(), $this->ana);
    $kept = $task(now()->subDays(10)->toDateTimeString(), $this->luis);
    // Una hora apartada no se borra sola: es el rastro de un pago.
    $hold = bookingHold($this->ws, $this->ana, $this->service, ['status' => 'expired']);
    DB::table('booking_holds')->update(['created_at' => now()->subDays(400)]);

    $this->artisan('igr:retention:purge')->assertSuccessful();
    $left = bookingIn($this->ws, fn () => [DB::table('booking_access_links')->pluck('id')->all(), ChatTask::query()->find($gone->id)?->data, ChatTask::query()->find($kept->id)?->data, BookingHold::query()->whereKey($hold->id)->exists()]);
    expect($left)->toBe([[$recent->id], null, ['answers' => ['q1' => 'x']], true])->and($old->id)->not->toBe($recent->id);
});
