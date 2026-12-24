<?php

use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Support\TemplateContext;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateNeeds;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\WaitingFlows;

require_once __DIR__.'/../SalesQuotes/QuoteFixtures.php';

uses(WaitingFlows::class);

/*
 * Lo que los mensajes pueden decir de lo que no ha pasado (0.93.0): la cotización con su enlace, el cobro con el suyo mientras se pueda pagar y
 * la suscripción que se renueva. Se lee al armar cada mensaje, no cuando empezó el recorrido.
 */

beforeEach(function () {
    Queue::fake([SendMessageJob::class]);
    $this->waitingWorld(real: true); // miércoles 18 de noviembre, 10:00
});

/** Lo que le llega a una plantilla del recorrido que va en curso. */
function wtdVars($test, ?FlowRun $run = null): array
{
    $run ??= $test->runs()[0];

    return $test->inside(fn () => TemplateContext::build(new RunState($test->ws, Flow::query()->findOrFail($run->flow_id), $run, Graph::fromArray(['nodes' => []]), $test->contact, 1, null, CarbonImmutable::now())));
}

function wtdQuote($test, array $more = []): SalesQuote
{
    return $test->inside(function () use ($test, $more) {
        $desk = app(QuoteDesk::class);

        return $desk->sent($desk->create(sqtInput($more), $test->contact, userId: $test->owner->id), 'whatsapp', $test->owner->id);
    });
}

function wtdEmail($test, string $html, string $subject = 'Hola'): Template
{
    return $test->inside(fn () => Template::query()->create(['workspace_id' => $test->ws->id, 'channel' => 'email', 'name' => 'Mío', 'status' => 'ready', 'category' => 'marketing', 'subject' => $subject,
        'body_html' => '<html><body>'.$html.'<a href="{{ enlaces.baja }}">Darme de baja</a></body></html>']));
}

it('la cotización que nadie contestó dice qué es, cuánto vale, hasta cuándo sirve y dónde se ve', function () {
    $this->waitingFlow($this->watchOf('quote_unanswered', 1, 'days'));
    $quote = wtdQuote($this, ['valid_until' => '2026-11-30']);

    $this->later(1460);

    $vars = wtdVars($this)['cotizacion'];
    expect($vars)->toMatchArray(['servicio' => 'Pintar la casa', 'valor' => '1200000.00', 'moneda' => 'COP', 'enlace' => $this->inside(fn () => QuoteLink::url($this->ws, $quote))])
        ->and($vars['rango'])->toContain('1.200.000')->and($vars['vence'])->toContain('noviembre');
});

it('el enlace de una cotización sale corto con su propia clave: no se guarda ni se cuenta el clic', function () {
    $template = wtdEmail($this, '<a href="{{ cotizacion.enlace }}">Ver la cotización</a>');
    $this->waitingFlow($this->watchOf('quote_unanswered', 1, 'days'), [['id' => 'mail', 'type' => 'send_email', 'config' => ['template_id' => $template->publicId()]]]);
    $quote = wtdQuote($this);

    $this->later(1460);

    $key = QuoteLink::token($quote);
    $sent = $this->inside(fn () => Message::query()->where('source_type', 'flow')->sole());
    expect((string) json_encode($sent->payload, JSON_UNESCAPED_SLASHES))->toContain('/c/'.$key)->not->toContain('/cotizacion/')
        ->and(DB::table('tracked_links')->where('url', 'like', '%cotizacion%')->count())->toBe(0);

    $this->get('/c/'.$key)->assertRedirect($this->inside(fn () => QuoteLink::url($this->ws, $quote)))->assertHeader('Referrer-Policy', 'no-referrer');
    $this->get('/c/'.substr($key, 0, 63).(str_ends_with($key, 'a') ? 'b' : 'a'))->assertNotFound();
});

it('el enlace de un cobro está mientras se pueda pagar; después, el mensaje ya no lo lleva', function (array $attrs, bool $there) {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'));
    $link = $this->inside(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'wompi', 'contact_id' => $this->contact->id, 'kind' => 'payment', 'concept' => 'Diseño del logo',
        'amount' => '150000.00', 'currency' => 'COP', 'status' => 'pending', 'external_id' => Str::random(8), 'url' => 'https://checkout.wompi.co/l/abc123', 'expires_at' => now()->addDays(10)]));
    $this->later(1460);
    $this->inside(fn () => PaymentLink::query()->whereKey($link->id)->update(array_map(fn ($v) => is_callable($v) ? $v() : $v, $attrs)));

    $vars = wtdVars($this)['cobro'];

    expect($vars)->toMatchArray(['concepto' => 'Diseño del logo', 'valor' => '150000.00', 'moneda' => 'COP'])->and($vars['enlace'] ?? null)->toBe($there ? 'https://checkout.wompi.co/l/abc123' : null);
})->with([
    'sin pagar' => [[], true],
    'pagado' => [['status' => 'paid', 'paid_at' => fn () => now()], false],
    'vencido' => [['expires_at' => fn () => now()->subMinute()], false],
    'anulado' => [['status' => 'cancelled'], false],
]);

it('no deja prender un mensaje con un dato que esa automatización no trae, y dice cuál', function (string $html, array $trigger, ?string $missing) {
    $template = wtdEmail($this, $html);
    $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Prueba'])->assertCreated()->json('id');

    $issues = $this->patchJson($this->api('/'.$id), ['trigger' => $trigger, 'graph' => self::chain([['id' => 'n1', 'type' => 'send_email', 'config' => ['template_id' => $template->publicId()]]])])->assertOk()->json('issues');

    $missing === null ? expect($issues)->toBe([]) : expect($issues['n1'][0])->toContain('necesita '.$missing);
})->with([
    'el enlace de pago, con un cobro sin pagar' => ['{{ cobro.enlace }}', ['type' => 'watch', 'moment' => 'payment_link_unpaid', 'for' => ['value' => 1, 'unit' => 'days']], null],
    'el enlace de pago, cuando ya pagó' => ['{{ cobro.enlace }}', ['type' => 'event', 'event' => 'payment_link.paid'], 'un cobro sin pagar'],
    'lo que se cobró, cuando ya pagó' => ['{{ cobro.concepto }}', ['type' => 'event', 'event' => 'payment_link.paid'], null],
    'el enlace de pago, a mano' => ['{{ cobro.enlace }}', ['type' => 'manual'], 'un cobro sin pagar'],
    'la suscripción, antes de renovarse' => ['{{ suscripcion.fecha }}', ['type' => 'watch', 'moment' => 'subscription_renews', 'for' => ['value' => 6, 'unit' => 'days']], null],
    'la suscripción, en una cita' => ['{{ suscripcion.fecha }}', ['type' => 'event', 'event' => 'appointment.booked'], 'una suscripción'],
    'la cotización sin respuesta' => ['{{ cotizacion.enlace }}', ['type' => 'watch', 'moment' => 'quote_unanswered', 'for' => ['value' => 2, 'unit' => 'days']], null],
    'la cita sin confirmar' => ['{{ cita.hora }}', ['type' => 'watch', 'moment' => 'appointment_unconfirmed', 'for' => ['value' => 24, 'unit' => 'hours']], null],
    'una cita en un chat sin responder' => ['{{ cita.hora }}', ['type' => 'watch', 'moment' => 'chat_unanswered', 'for' => ['value' => 30, 'unit' => 'minutes']], 'una cita'],
]);

it('de los datos que faltan, dice el más preciso y una sola vez', function () {
    expect(TemplateNeeds::words(['cobro', 'cobro_pendiente']))->toBe('un cobro sin pagar')->and(TemplateNeeds::words(['pedido', 'pago']))->toBe('un pedido que espera el pago');
});
