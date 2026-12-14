<?php

use App\Domain\Bookings\Chat\ChatBookingReply;
use App\Domain\Bookings\Listeners\AppointmentReply;
use App\Domain\Capture\Listeners\TeamOptInInbound;
use App\Domain\Capture\Listeners\WhatsAppLinkInbound;
use App\Domain\Capture\Listeners\WidgetClaimInbound;
use App\Domain\Inbox\Events\InboundHints;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Intelligence\Ai\Agent\Listeners\ActionConfirmationReply;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Inbound\InboundHandler;
use Carbon\CarbonImmutable;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Pistas del mensaje entrante (0.42.0, rendimiento): los oyentes de `InboundMessageReceived` que solo atienden un
 * botón, un «(ref: …)» o una respuesta corta no se encolan ni consultan nada con un texto cualquiera. Las pistas no
 * llevan datos personales y son un superconjunto de lo que cada oyente revisa: nunca dejan fuera un mensaje que antes
 * atendía.
 */

beforeEach(function () {
    $this->setUpMessaging();
});

/** Los oyentes que solo atienden botones, «(ref: …)» o respuestas cortas. */
const HINTED_QUEUED = [WhatsAppLinkInbound::class, WidgetClaimInbound::class, TeamOptInInbound::class, ChatBookingReply::class, ActionConfirmationReply::class];

function hintsInbound($test, string $id, ?string $text, ?string $button = null): void
{
    app(InboundHandler::class)->handle($test->wa, new InboundMessage(
        from: '+573001234567', providerMessageId: $id, type: $button !== null ? 'button' : 'text', at: CarbonImmutable::now(),
        text: $text, buttonPayload: $button,
    ));
}

/** @return list<class-string> */
function hintsQueued(): array
{
    return Queue::pushed(CallQueuedListener::class)->map(fn (CallQueuedListener $job) => $job->class)
        ->filter(fn (string $class) => in_array($class, HINTED_QUEUED, true))->unique()->sort()->values()->all();
}

it('arma pistas sin datos personales: botón, «ref:», respuesta corta y canal', function () {
    $plain = InboundHints::of(Channel::WhatsApp, 'Hola, quisiera saber el precio del envío a Pereira', null);
    expect([$plain->whatsapp, $plain->button, $plain->ref, $plain->short])->toBe([true, false, false, false]);

    $ref = InboundHints::of(Channel::WhatsApp, 'Hola, me interesa este producto (ref: WACDEF34)', null);
    expect($ref->ref)->toBeTrue()->and($ref->short)->toBeFalse();

    expect(InboundHints::of(Channel::Web, null, 'bk1:abc')->button)->toBeTrue()
        ->and(InboundHints::of(Channel::Web, null, 'bk1:abc')->whatsapp)->toBeFalse()
        ->and(InboundHints::of(Channel::WhatsApp, '¡Sí, confirmo!', null)->short)->toBeTrue()
        ->and(InboundHints::of(Channel::WhatsApp, 'si 👍 👍 👍 👍 👍', null)->short)->toBeTrue()
        ->and(InboundHints::of(Channel::WhatsApp, '👍', null)->short)->toBeFalse()
        ->and(InboundHints::of(Channel::WhatsApp, 'uno dos tres cuatro cinco', null)->short)->toBeFalse();

    // Nada del texto viaja en las pistas: solo cuatro casillas.
    expect(array_keys(get_object_vars($plain)))->toBe(['whatsapp', 'button', 'ref', 'short']);
});

it('toda respuesta corta que atienden las citas y las confirmaciones del agente queda marcada como corta', function () {
    $words = [];
    foreach ([[AppointmentReply::class, 'CONFIRM'], [AppointmentReply::class, 'RESCHEDULE'], [ActionConfirmationIds::class, 'YES'], [ActionConfirmationIds::class, 'NO']] as [$class, $const]) {
        $words = [...$words, ...(new ReflectionClassConstant($class, $const))->getValue()];
    }
    foreach ($words as $w) {
        foreach ([$w, mb_strtoupper($w), $w.' gracias', '¡'.$w.'!', $w.' ✅'] as $text) {
            $answers = ActionConfirmationIds::shortAnswer($text) !== null;
            $hint = InboundHints::of(Channel::WhatsApp, $text, null)->short;
            // Si el oyente lo atiende, la pista dice que es corta.
            expect(! $answers || $hint)->toBeTrue("«{$text}»");
        }
        expect(InboundHints::of(Channel::WhatsApp, $w, null)->short)->toBeTrue("«{$w}»");
    }
});

it('un texto cualquiera no encola los oyentes de botones ni de «ref:» (0.42.0)', function () {
    Queue::fake();
    hintsInbound($this, 'wamid.H1', 'Hola, quisiera saber el precio del envío a Pereira');

    expect(hintsQueued())->toBe([]);
});

it('un «(ref: …)» encola solo los oyentes del enlace y del widget', function () {
    Queue::fake();
    hintsInbound($this, 'wamid.H2', 'Hola, vengo de la página (ref: K7Q2ABC)');

    expect(hintsQueued())->toBe([WhatsAppLinkInbound::class, WidgetClaimInbound::class]);
});

it('un toque de botón encola a todos y un «sí» solo a las confirmaciones del agente', function () {
    Queue::fake();
    hintsInbound($this, 'wamid.H3', 'Sí', 'igr_optin:y:12');
    $sorted = HINTED_QUEUED;
    sort($sorted);
    expect(hintsQueued())->toBe($sorted);

    Queue::fake();
    hintsInbound($this, 'wamid.H4', 'Sí, gracias');
    expect(hintsQueued())->toBe([ActionConfirmationReply::class]);
});

it('con pistas de un texto cualquiera, los oyentes no hacen ninguna consulta; sin pistas revisan como antes', function () {
    $hints = InboundHints::of(Channel::WhatsApp, 'Hola, quisiera saber el precio del envío a Pereira', null);
    $event = fn (?InboundHints $h) => new InboundMessageReceived($this->ws->id, 'msg_x', 'cnv_x', $this->contact->id, false, $h);

    $count = function (InboundMessageReceived $e): int {
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        foreach ([...HINTED_QUEUED, AppointmentReply::class] as $class) {
            $listener = app($class);
            if (! method_exists($listener, 'shouldQueue') || $listener->shouldQueue($e)) {
                $listener->handle($e);
            }
        }

        return $n;
    };

    expect($count($event($hints)))->toBe(0);
    // Sin pistas (un evento armado a mano) cada oyente carga el espacio de trabajo y busca el mensaje.
    expect($count($event(null)))->toBeGreaterThanOrEqual(12);
});
