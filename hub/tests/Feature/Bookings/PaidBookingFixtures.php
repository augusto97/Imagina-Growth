<?php

use App\Domain\Bookings\Actions\ScheduleAppointment;
use App\Domain\Bookings\Contracts\BookingChatMessages;
use App\Domain\Bookings\Data\BookingOutcome;
use App\Domain\Bookings\Data\BookingRequest;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Ayudas de las pruebas de apartar y cobrar (0.79.0): un Mercado Pago de mentiras y los pasos de cada historia. Todas llevan
 * el prefijo `paid`. Ninguna llamada sale a una pasarela de verdad: lo que no se simula aquí falla (`preventStrayRequests`).
 */

/** Mercado Pago de mentiras: los pagos que «hay», las llamadas que recibió y si está caído. */
final class PaidGateway
{
    /** @var array<string, array<string, mixed>> */
    public array $payments = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    public array $calls = [];

    public bool $down = false;

    /** Si la búsqueda ya trae los pagos (a veces tarda). */
    public bool $search = true;

    /** @var (Closure(string): void)|null algo que pasa justo cuando la pasarela responde */
    public ?Closure $during = null;

    public function route(HttpRequest $r): mixed
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if (! str_starts_with($r->url(), 'https://api.mercadopago.com/')) {
            return str_starts_with($r->url(), 'https://') && ! str_contains($r->url(), 'clickhouse') ? Http::response([], 404) : null;
        }
        $this->calls[] = ['method' => $r->method(), 'path' => $path, 'body' => $r->data()];
        if ($this->during !== null) {
            ($this->during)($path);
        }
        if ($this->down) {
            return Http::failedConnection();
        }
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

        return match (true) {
            $path === '/checkout/preferences' => Http::response(['id' => 'pref-'.count($this->calls), 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=pref-'.count($this->calls)], 201),
            str_starts_with($path, '/checkout/preferences/') => Http::response(['id' => 'ok']),
            $path === '/v1/payments/search' => Http::response(['results' => $this->search ? array_values(array_filter($this->payments,
                fn (array $p) => $p['external_reference'] === ($query['external_reference'] ?? null))) : []]),
            default => isset($this->payments[basename($path)]) ? Http::response($this->payments[basename($path)]) : Http::response(['message' => 'not found'], 404),
        };
    }

    /** @return list<string> los enlaces que se cerraron en la pasarela */
    public function closed(): array
    {
        return array_values(array_map(fn (array $c) => basename($c['path']), array_filter($this->calls, fn (array $c) => $c['method'] === 'PUT')));
    }

    public function created(): int
    {
        return count(array_filter($this->calls, fn (array $c) => $c['path'] === '/checkout/preferences'));
    }
}

/** Una cuenta de Mercado Pago conectada, un servicio que se paga antes y el Mercado Pago de mentiras. */
function paidSetup($test, array $service = []): void
{
    $test->mp = new PaidGateway;
    Http::fake(fn (HttpRequest $r) => $test->mp->route($r));
    $test->ws->forceFill(['currency' => 'COP', 'timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $test->account = bookingIn($test->ws, fn () => PaymentAccount::query()->create(['workspace_id' => $test->ws->id, 'provider' => 'mercadopago', 'name' => 'Pinturas La 14',
        'mode' => 'production', 'currency' => 'COP', 'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba'], 'external_id' => '123456']));
    $test->service = bookingService($test->ws, $service + ['name' => 'Soporte por horas', 'slug' => 'soporte-por-horas', 'location' => 'online', 'payment_mode' => 'before', 'hold_minutes' => 30]);
}

/** Pide la hora como la persona (o como se diga) y devuelve lo que quedó. */
function paidBook($test, Contact $contact, CarbonImmutable $at, array $request = [], ?BookingService $service = null): BookingOutcome
{
    return bookingIn($test->ws, fn () => app(ScheduleAppointment::class)->handle($test->ws, $service ?? $test->service, $at, $contact,
        new BookingRequest(...$request + ['identity' => 'chat', 'channel' => 'agent'])));
}

/** Un pago en Mercado Pago (aprobado, salvo que se diga otra cosa), sin aviso. */
function paidPayment($test, PaymentLink $link, string $id = '9001', array $extra = []): void
{
    $test->mp->payments[$id] = $extra + ['id' => (int) $id, 'status' => 'approved', 'transaction_amount' => (float) $link->amount, 'currency_id' => $link->currency,
        'payment_type_id' => 'bank_transfer', 'payment_method_id' => 'pse', 'date_approved' => now()->format('Y-m-d\TH:i:s.vP'), 'external_reference' => $link->publicId()];
}

/** El aviso de Mercado Pago: dice qué pago mirar. */
function paidNotify($test, string $id = '9001')
{
    return $test->postJson("/webhooks/pagos/mercadopago/{$test->account->publicId()}?data.id={$id}&type=payment", ['type' => 'payment', 'action' => 'payment.updated', 'data' => ['id' => $id]]);
}

/** Paga y avisa. */
function paidPay($test, PaymentLink $link, string $id = '9001', array $extra = []): void
{
    paidPayment($test, $link, $id, $extra);
    paidNotify($test, $id)->assertOk();
}

/** Lo que hace el servidor cada minuto. */
function paidMinute($test): void
{
    $test->artisan('igr:bookings:holds')->assertSuccessful();
}

/** @return list<Appointment> */
function paidAppointments($test): array
{
    return bookingIn($test->ws, fn () => Appointment::query()->orderBy('created_at')->get()->all());
}

function paidHoldOf($test, string $id): BookingHold
{
    return bookingIn($test->ws, fn () => BookingHold::query()->findOrFail($id));
}

/** @return list<string> */
function paidAudits($test, string $prefix = ''): array
{
    return bookingIn($test->ws, fn () => AuditLog::query()->where('action', 'like', $prefix.'%')->orderBy('id')->pluck('action')->all());
}

/** Un chat de WhatsApp abierto de esa persona. */
function paidChat($test, Contact $contact): Conversation
{
    return bookingIn($test->ws, function () use ($test, $contact) {
        $wa = ChannelAccount::query()->firstOrCreate(['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'external_id' => '1111'], ['provider' => 'meta_cloud', 'display_name' => 'WhatsApp', 'identity' => '+57 300 0000000',
            'config' => ['access_token' => 'token-meta', 'phone_number_id' => '1111', 'waba_id' => '2222'], 'status' => 'active']);

        return Conversation::query()->create(['workspace_id' => $test->ws->id, 'channel_account_id' => $wa->id, 'contact_id' => $contact->id, 'status' => 'open', 'ai_mode' => 'auto',
            'last_message_at' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]);
    });
}

/** El chat de mentiras: anota cada mensaje de una hora apartada y dice si salió. */
final class PaidMessages implements BookingChatMessages
{
    /** @var list<array{0: string, 1: string}> qué mensaje y de qué apartado */
    public array $sent = [];

    public bool $works = true;

    /** @var (Closure(string): void)|null */
    public ?Closure $during = null;

    private function say(string $what, BookingHold $hold): bool
    {
        if ($this->during !== null) {
            ($this->during)($what);
        }
        if ($this->works && $hold->conversation_id !== null && (in_array($what, ['held'], true) || ! in_array([$what, $hold->id], $this->sent, true))) {
            $this->sent[] = [$what, $hold->id];
        }

        return $this->works && $hold->conversation_id !== null;
    }

    public function held(Workspace $ws, BookingHold $hold, PaymentLink $link): bool
    {
        return $this->say('held', $hold);
    }

    public function reminder(Workspace $ws, BookingHold $hold, PaymentLink $link): bool
    {
        return $this->say('reminder', $hold);
    }

    public function extended(Workspace $ws, BookingHold $hold): bool
    {
        return $this->say('extended', $hold);
    }

    public function confirmed(Workspace $ws, BookingHold $hold, Appointment $appointment): bool
    {
        return $this->say('confirmed', $hold);
    }

    public function expired(Workspace $ws, BookingHold $hold): bool
    {
        return $this->say('expired', $hold);
    }

    public function unplaced(Workspace $ws, BookingHold $hold): bool
    {
        return $this->say('unplaced', $hold);
    }
}

function paidMessages(): PaidMessages
{
    $fake = new PaidMessages;
    app()->instance(BookingChatMessages::class, $fake);

    return $fake;
}

/** @return list<string> los asuntos de los correos que salieron */
function paidMails($test): array
{
    return array_values(array_map(fn ($m) => (string) $m->context['subject'], array_filter($test->mailer->dispatched, fn ($m) => $m->channel->value === 'email')));
}
