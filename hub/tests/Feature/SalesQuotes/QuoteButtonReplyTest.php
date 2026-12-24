<?php

use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Events\InboundHints;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Message;
use App\Domain\SalesQuotes\Chat\QuoteButtonReply;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteLink;
use Illuminate\Support\Str;

require_once __DIR__.'/QuotePageFixtures.php';

/*
 * Los botones de los recordatorios de «Cotización sin respuesta» (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): quien toca «Quiero seguir»
 * recibe el enlace enseguida, y «Por ahora no» es la misma respuesta que en la página.
 */

beforeEach(function () {
    sqtSetup($this);
    $this->chat = paidChat($this, $this->ana);
    $this->quote = sqtSent($this, [], null, ['chat' => $this->chat, 'via' => 'inbox']);
    $this->mailer->dispatched = [];
});

/** El recordatorio que mandó la automatización y lo que la persona tocó o escribió debajo. */
function sqbTap($test, ?string $button, string $text = 'Quiero seguir', ?string $quoteId = null, bool $context = true, ?string $contactId = null): Message
{
    return bookingIn($test->ws, function () use ($test, $button, $text, $quoteId, $context, $contactId) {
        $row = ['workspace_id' => $test->ws->id, 'contact_id' => $test->ana->id, 'conversation_id' => $test->chat->id, 'channel_account_id' => $test->chat->channel_account_id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud'];
        $run = FlowRun::query()->create(['workspace_id' => $test->ws->id, 'flow_id' => strtoupper((string) Str::ulid()), 'flow_version_id' => strtoupper((string) Str::ulid()), 'contact_id' => $test->ana->id,
            'status' => FlowRun::EXITED, 'started_at' => now()->subDays(2), 'context' => ['trigger' => 'quote.sent', 'props' => ['quote_id' => $quoteId ?? $test->quote->publicId()]]]);
        Message::query()->create($row + ['direction' => 'out', 'source_type' => 'flow', 'kind' => 'marketing', 'status' => 'delivered', 'provider_message_id' => 'wamid.'.$run->id, 'idempotency_key' => "run:{$run->id}:wa1:1"]);

        return Message::query()->create(['contact_id' => $contactId ?? $test->ana->id] + $row + ['direction' => 'in', 'source_type' => 'inbox', 'kind' => 'service', 'status' => 'delivered', 'provider_message_id' => 'wamid.in'.Str::random(8),
            'payload' => array_filter(['type' => 'button', 'text' => $text, 'button_payload' => $button, 'context_id' => $context ? 'wamid.'.$run->id : null])]);
    });
}

/** Lo que se contestó en el chat. @return list<string> */
function sqbSaid($test, Message $in): array
{
    app(QuoteButtonReply::class)->handle(new InboundMessageReceived($test->ws->id, $in->id, $test->chat->id, (string) $in->contact_id, false));

    return array_values(array_map(fn (OutboundMessage $m) => (string) ($m->context['text'] ?? ''), array_filter($test->mailer->dispatched, fn (OutboundMessage $m) => $m->channel === Channel::WhatsApp)));
}

it('«Quiero seguir» y «Mantenerla» le mandan el enlace enseguida, en el mismo chat', function (string $button, bool $context) {
    $said = sqbSaid($this, sqbTap($this, $button, context: $context));
    $url = bookingIn($this->ws, fn () => QuoteLink::url($this->ws, $this->quote));

    expect($said)->toBe(['¡Qué bien! Vale hasta el martes 19 de enero. Aquí la revisas y la aceptas: '.$url])
        ->and($this->mailer->dispatched[0]->channelAccountId)->toBe($this->chat->channel_account_id)->and($this->mailer->dispatched[0]->kind->value)->toBe('service')
        ->and(sqtNow($this, $this->quote)->status)->toBe('sent');
})->with([['quote_accept', true], ['quote_keep', true], ['quote_accept', false]]); // sin decir a qué mensaje contesta: un número no oficial

it('vencida le dice cómo pedir que la actualicen, y aceptada, que ya está', function () {
    $this->travel(20)->days();
    expect(sqbSaid($this, sqbTap($this, 'quote_accept')))->toHaveCount(1)->and($this->mailer->dispatched[0]->context['text'])->toContain('ya venció')->toContain('pide que la actualicemos');

    $this->travelBack();
    $this->travelTo('2027-01-05 09:00');
    $other = sqtSent($this, [], null, ['chat' => $this->chat, 'via' => 'inbox']);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($other, QuoteAcceptance::contact($other->version, [], 'Ana Ruiz')));
    $this->mailer->dispatched = [];
    foreach (['quote_keep', 'quote_decline'] as $button) {
        expect(collect(sqbSaid($this, sqbTap($this, $button, quoteId: $other->publicId())))->last())->toContain('ya la aceptaste');
    }
    expect(sqtNow($this, $other)->status)->toBe('accepted');
});

it('«Por ahora no» queda como dicho en su página: quien la mandó se entera y ella la puede aceptar después', function () {
    $said = sqbSaid($this, sqbTap($this, 'quote_decline', 'Por ahora no'));

    expect($said)->toHaveCount(1)->and($said[0])->toStartWith('Listo, gracias por contarnos.')->and(sqtNow($this, $this->quote)->status)->toBe('declined')
        ->and(sqtNotices('quote.declined'))->toHaveCount(1)->and(sqpText(sqpOpen($this, $this->quote)))->toContain('Aceptar la cotización');

    $this->mailer->dispatched = [];
    expect(sqbSaid($this, sqbTap($this, 'quote_accept'))[0])->toStartWith('¡Qué bien!'); // cambió de idea
});

it('lo que no es de una cotización de aquí lo atiende el agente o el equipo', function () {
    $draft = sqtDraft($this);
    $gone = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($gone, $this->owner->id));
    $eva = bookingContact($this->ws, ['first_name' => 'Eva', 'phone' => '+573009998877', 'email' => 'eva@correo.co']);
    $hers = sqtSent($this, [], $eva);
    $this->mailer->dispatched = [];

    $not = [
        sqbTap($this, 'quote_question', 'Tengo una pregunta'), sqbTap($this, null, 'Quiero seguir'), sqbTap($this, 'subscription_keep'),
        sqbTap($this, 'quote_accept', quoteId: 'quo_01MAMBTC6T698J1MQESSPR42EH'), // la del cotizador de la web
        sqbTap($this, 'quote_accept', quoteId: $draft->publicId()), sqbTap($this, 'quote_accept', quoteId: $gone->publicId()), sqbTap($this, 'quote_accept', quoteId: $hers->publicId()),
    ];
    foreach ($not as $in) {
        expect(sqbSaid($this, $in))->toBe([])->and(bookingIn($this->ws, fn () => QuoteButtonReply::handles($in)))->toBeFalse();
    }
});

it('ni el agente ni la respuesta automática contestan encima, y un texto cualquiera no encola nada', function () {
    $ai = FakeAiGateway::install();
    $ai->reply('Con gusto. ¿Qué quieres saber?');
    bookingIn($this->ws, function () {
        AgentSettings::current($this->ws->id)->forceFill(['enabled' => true])->save();
        $this->chat->forceFill(['ai_mode' => 'auto'])->save();
    });
    $tap = sqbTap($this, 'quote_accept');
    bookingIn($this->ws, fn () => app(SalesAgent::class)->onInbound($this->chat->refresh(), $tap));
    expect($ai->requests)->toBe([]);
    bookingIn($this->ws, fn () => app()->call([new SendAutoReply($this->ws->id, $this->chat->id, $tap->id, AutoReply::KINDS[0]), 'handle']));
    expect($this->mailer->dispatched)->toBe([]);

    bookingIn($this->ws, fn () => app(SalesAgent::class)->onInbound($this->chat->refresh(), sqbTap($this, 'quote_question', 'Tengo una pregunta')));
    expect($ai->requests)->not->toBe([]);

    $event = fn (?string $text, ?string $button) => new InboundMessageReceived($this->ws->id, $tap->id, $this->chat->id, $this->ana->id, false, InboundHints::of(Channel::WhatsApp, $text, $button));
    expect(app(QuoteButtonReply::class)->shouldQueue($event('quiero seguir', null)))->toBeFalse()->and(app(QuoteButtonReply::class)->shouldQueue($event('Quiero seguir', 'quote_accept')))->toBeTrue();
});
