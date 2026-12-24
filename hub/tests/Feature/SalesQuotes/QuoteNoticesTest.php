<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\Services\Leads\Close\StageAsks;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/QuotePageFixtures.php';

/*
 * Quién se entera de lo que pasa con una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.4), la copia que recibe el cliente y lo que
 * le pasa a su lead.
 */

beforeEach(fn () => sqtSetup($this));

/** @return list<array<string, mixed>> los avisos de ese tipo, completos */
function sqnNotices(string $kind): array
{
    return Queue::pushed(DeliverTeamNotice::class)->map(fn ($j) => $j->notice)->filter(fn (array $n) => $n['kind'] === $kind)->values()->all();
}

/** Lo que salió por un canal hacia el cliente. @return list<string> */
function sqnSaid($test, string $channel = 'whatsapp'): array
{
    return array_values(array_map(fn ($m) => (string) ($m->context['text'] ?? ''), array_filter($test->mailer->dispatched, fn ($m) => $m->channel->value === $channel)));
}

function sqnLead($test, array $attrs = []): Lead
{
    return bookingIn($test->ws, function () use ($test, $attrs) {
        $pipeline = Pipelines::default($test->ws->id);

        return Lead::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $test->ana->id, 'pipeline_id' => $pipeline->id, 'stage' => Pipelines::firstOpen($pipeline), 'stage_changed_at' => now()]);
    });
}

it('cuando la abre se entera quien la mandó, con el chat a un toque; al otro día, que la volvió a abrir', function () {
    $chat = paidChat($this, $this->ana);
    $quote = sqtSent($this, [], null, ['chat' => $chat, 'via' => 'inbox']);
    sqtDo($this, fn (QuoteDesk $d) => $d->opened($quote));
    sqtDo($this, fn (QuoteDesk $d) => $d->opened($quote)); // la misma visita

    $n = sqnNotices('quote.viewed');
    expect($n)->toHaveCount(1)->and($n[0]['title'])->toBe('Ana Ruiz abrió tu cotización')->and($n[0]['body'])->toContain('Pintar la casa, $1.200.000.')
        ->and($n[0]['path'])->toBe('bandeja/'.$chat->publicId())->and($n[0]['userIds'])->toBe([$this->owner->id])->and($n[0]['group'])->toBe('conversations')
        ->and($n[0]['pushActions'])->toBe([['action' => 'reply', 'title' => 'Escribirle']]);

    $this->travel(2)->hours();
    sqtDo($this, fn (QuoteDesk $d) => $d->opened($quote));
    expect(sqnNotices('quote.viewed'))->toHaveCount(1); // como mucho una al día
    $this->travel(1)->days();
    sqtDo($this, fn (QuoteDesk $d) => $d->opened($quote));
    expect(sqnNotices('quote.viewed')[1]['title'])->toBe('Ana Ruiz volvió a abrir tu cotización');
});

it('si el chat ya lo tiene otra persona se enteran las dos, y cada una abre lo que puede ver', function () {
    $laura = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $chat = paidChat($this, $this->ana);
    $quote = sqtDraft($this, [], null, ['chat' => $chat, 'via' => 'inbox', 'userId' => $laura->id]);
    sqtDo($this, fn (QuoteDesk $d) => $d->sent($quote, 'whatsapp', $laura->id));
    $mateo = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    bookingIn($this->ws, fn () => $chat->forceFill(['assignee_id' => $mateo->id])->save());
    sqtDo($this, fn (QuoteDesk $d) => $d->opened($quote));

    $by = collect(sqnNotices('quote.viewed'))->keyBy(fn (array $n) => $n['userIds'][0]);
    expect($by)->toHaveCount(2)
        ->and($by[$laura->id]['title'])->toBe('Ana Ruiz abrió tu cotización')->and($by[$laura->id]['path'])->toBe('leads?tab=cotizaciones&cotizacion='.$quote->publicId())->and($by[$laura->id]['pushActions'])->toBe([])
        ->and($by[$mateo->id]['title'])->toBe('Ana Ruiz abrió la cotización 1')->and($by[$mateo->id]['path'])->toBe('bandeja/'.$chat->publicId());

    // Laura salió del equipo: se entera quien lo atiende.
    $this->ws->users()->detach($laura->id);
    sqpSign($this, $quote)->assertRedirect();
    expect(array_merge(...array_column(sqnNotices('quote.accepted'), 'userIds')))->toBe([$mateo->id]);
});

it('una que no salió de un chat abre la cotización, y sin nadie en el equipo avisa a quien ve todo', function () {
    $quote = sqtSent($this);
    sqpSign($this, $quote)->assertRedirect();
    $n = sqnNotices('quote.accepted');
    expect($n)->toHaveCount(1)->and($n[0]['title'])->toBe('Ana Ruiz aceptó tu cotización')->and($n[0]['path'])->toBe('leads?tab=cotizaciones&cotizacion='.$quote->publicId())
        ->and($n[0]['body'])->toContain('Ya puede pagar el anticipo de $600.000 en la misma página');

    $gone = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $other = sqtDraft($this, [], null, ['userId' => $gone->id]);
    sqtDo($this, fn (QuoteDesk $d) => $d->sent($other, 'email', $gone->id));
    $this->ws->users()->detach($gone->id);
    sqpSign($this, $other)->assertRedirect();
    expect(sqnNotices('quote.accepted')[1]['userIds'])->toBe([$this->owner->id])->and(sqnNotices('quote.accepted')[1]['title'])->toBe('Ana Ruiz aceptó la cotización 2');
});

it('dice por qué no, pide que la actualicen y avisa el día antes de vencerse', function () {
    $quote = sqtSent($this);
    sqpPost($this, $quote, 'ahora-no', ['motivo' => 'price'])->assertRedirect();
    expect(sqnNotices('quote.declined')[0]['title'])->toBe('Ana Ruiz dijo que no por ahora')->and(sqnNotices('quote.declined')[0]['body'])->toContain('«Es más de lo que quiero gastar».');

    $quote = sqtSent($this);
    $this->travelTo(sqtNow($this, $quote)->expires_at->setTimezone('America/Bogota')->subDay()->setTime(9, 5));
    $this->artisan('igr:sales-quotes:tick')->assertSuccessful();
    expect(sqnNotices('quote.expiring'))->toHaveCount(1)->and(sqnNotices('quote.expiring')[0]['title'])->toBe('Mañana se vence tu cotización para Ana Ruiz')
        ->and(sqnNotices('quote.expiring')[0]['body'])->toContain('Todavía no la ha abierto.');

    $this->travel(3)->days();
    sqpPost($this, $quote, 'actualizar')->assertRedirect();
    expect(sqnNotices('quote.renew'))->toHaveCount(1)->and(sqnNotices('quote.renew')[0]['title'])->toBe('Ana Ruiz pide que actualices tu cotización')->and(sqnNotices('quote.renew')[0]['body'])->toContain('Se venció el martes 19 de enero');
    sqpPost($this, $quote, 'pregunta');
    expect(Queue::pushed(DeliverTeamNotice::class)->filter(fn ($j) => str_contains($j->notice['kind'], 'question')))->toHaveCount(0); // el mensaje que escribe ya avisa
});

it('no avisa lo que hizo uno mismo en el panel, ni lo de alguien que no es cliente', function () {
    $laura = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $quote = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($quote, QuoteAcceptance::staff($laura->id)));
    $n = sqnNotices('quote.accepted');
    expect($n)->toHaveCount(1)->and($n[0]['excludeUserId'])->toBe($laura->id)->and($n[0]['body'])->toStartWith('Lo anotó '.$laura->name.'.');

    bookingIn($this->ws, fn () => Contact::query()->whereKey($this->ana->id)->update(['relationship' => 'team']));
    $quote = sqtSent($this);
    sqpSign($this, $quote)->assertRedirect();
    expect(sqnNotices('quote.accepted'))->toHaveCount(1);
});

/** Los mensajes quedan en la tabla, como los deja el despachador de verdad: la página mira ahí por dónde salió la copia. */
function sqnKeepMessages($test): void
{
    $test->mailer->respondWith(function ($m) {
        $row = Message::withoutWorkspaceScope()->create(['workspace_id' => $m->workspaceId, 'contact_id' => $m->contactId, 'channel' => $m->channel->value, 'kind' => $m->kind->value, 'direction' => 'out',
            'provider' => 'test', 'source_type' => $m->sourceType, 'source_id' => $m->sourceId, 'idempotency_key' => $m->idempotencyKey, 'status' => 'sent', 'payload' => [], 'queued_at' => now()]);

        return DispatchResult::queued($row->id);
    });
}

it('al aceptarla le llega su copia por el chat, una vez, y la página lo dice', function () {
    sqnKeepMessages($this);
    $quote = sqtSent($this, [], null, ['chat' => paidChat($this, $this->ana), 'via' => 'inbox']);
    sqpSign($this, $quote)->assertRedirect(sqpPath($this, $quote, '?listo=si'));
    sqpSign($this, $quote)->assertRedirect();

    $said = array_values(array_filter(sqnSaid($this), fn (string $t) => str_contains($t, 'copia')));
    expect($said)->toHaveCount(1)->and($said[0])->toContain('¡Listo! Aceptaste «Pintar la casa» por $1.200.000.')->toContain('/cotizacion/')
        ->and(sqpText(sqpOpen($this, $quote, '?listo=si')))->toContain('Te mandamos tu copia por el chat.');
});

it('sin un chat, la copia va a su correo; sin correo, la copia es la página', function () {
    sqnKeepMessages($this);
    $quote = sqtSent($this);
    sqpSign($this, $quote)->assertRedirect();
    expect(paidMails($this))->toContain('Tu copia: Pintar la casa')->and(sqpText(sqpOpen($this, $quote, '?listo=si')))->toContain('Te mandamos tu copia al correo.');

    $sin = bookingContact($this->ws, ['first_name' => 'Pedro', 'last_name' => 'Gómez', 'email' => null, 'phone' => null]);
    $quote = sqtSent($this, [], $sin);
    sqpSign($this, $quote)->assertRedirect();
    expect(sqpText(sqpOpen($this, $quote, '?listo=si')))->toContain('Tu copia es esta página: guarda el enlace.');
});

it('si la acepta pagando recibe un solo mensaje, con su enlace; si la anota el equipo, ninguno', function () {
    $chat = paidChat($this, $this->ana);
    $quote = sqtSent($this, [], null, ['chat' => $chat, 'via' => 'inbox']);
    paidPay($this, sqtCharge($this, $quote, 'inbox'));

    expect(sqtNow($this, $quote)->status)->toBe('accepted')->and(sqnSaid($this))->toHaveCount(1)
        ->and(sqnSaid($this)[0])->toContain('¡Recibimos tu anticipo de $600.000 por Pintar la casa!')->toContain('/cotizacion/')->not->toContain('aceptada')
        ->and(sqnNotices('quote.accepted'))->toBe([])->and(sqnNotices('payment.received'))->toHaveCount(1);

    $other = sqtSent($this, [], null, ['chat' => $chat, 'via' => 'inbox']);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($other, QuoteAcceptance::staff($this->owner->id)));
    expect(sqnSaid($this))->toHaveCount(1);
});

it('el pago de una sin chat le avisa a quien la mandó y abre la cotización', function () {
    $laura = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $quote = sqtDraft($this, [], null, ['userId' => $laura->id]);
    sqtDo($this, fn (QuoteDesk $d) => $d->sent($quote, 'email', $laura->id));
    paidPay($this, sqtCharge($this, $quote));

    $n = sqnNotices('payment.received');
    expect($n)->toHaveCount(1)->and($n[0]['userIds'])->toBe([$laura->id])->and($n[0]['path'])->toBe('leads?tab=cotizaciones&cotizacion='.$quote->publicId())
        ->and(paidMails($this))->toContain('Tu copia: Pintar la casa'); // sin chat no hubo mensaje del pago
});

it('al aceptarla el lead toma su valor; si pagan, lo gana el pago con lo que entró', function () {
    $lead = sqnLead($this, ['value_ws' => '900000']);
    $quote = sqtSent($this, [], null, ['lead' => $lead]);
    expect((string) $lead->refresh()->value_ws)->toBe('900000.00');
    sqpSign($this, $quote)->assertRedirect();
    expect((string) $lead->refresh()->value_ws)->toBe('1200000.00')->and($lead->isOpen())->toBeTrue();

    paidPay($this, sqtCharge($this, $quote));
    $sold = fn () => DB::table('leads')->where('id', $lead->id)->selectRaw(LeadMoney::SOLD.' AS sold')->value('sold');
    expect($lead->refresh()->won_at)->not->toBeNull()->and((string) $lead->value_ws)->toBe('1200000.00')->and((float) $sold())->toBe(600000.0);
});

it('si pagan sin aceptarla, el lead también queda con el valor de la cotización', function () {
    $lead = sqnLead($this);
    $quote = sqtSent($this, [], null, ['lead' => $lead]);
    paidPay($this, sqtCharge($this, $quote));
    expect((string) $lead->refresh()->value_ws)->toBe('1200000.00')->and($lead->won_by_payment)->toBeTrue();
});

it('con «ganado al aceptarla» el lead queda ganado sin esperar el pago, y uno ya ganado conserva lo suyo', function () {
    sqtSettings($this, ['win_on_accept' => true]);
    $lead = sqnLead($this);
    // Lo que el embudo le pide a una persona para ganarlo no frena al cliente que acepta.
    bookingIn($this->ws, function () {
        $pipeline = Pipelines::default($this->ws->id);
        $pipeline->forceFill(['stage_rules' => ['asks' => StageAsks::with($pipeline, ['won' => [['field' => 'city', 'must' => true], ['field' => 'timing', 'must' => true]]], now())]])->save();
        expect(StageAsks::for($pipeline->refresh(), 'won'))->toHaveCount(2);
    });
    sqpSign($this, sqtSent($this, [], null, ['lead' => $lead]))->assertRedirect();
    expect($lead->refresh()->won_at)->not->toBeNull()->and((string) $lead->value_ws)->toBe('1200000.00')->and($lead->won_by_payment)->toBeFalse();

    sqpSign($this, sqtSent($this, ['lines' => [['name' => 'Otra cosa', 'quantity' => '1', 'price' => '50000']]], null, ['lead' => $lead]))->assertRedirect();
    expect((string) $lead->refresh()->value_ws)->toBe('1200000.00');
});
