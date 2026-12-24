<?php

use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\SalesQuotes\Jobs\FinishAcceptedQuote;
use App\Domain\SalesQuotes\Jobs\TellQuoteTeam;
use App\Domain\SalesQuotes\Page\QuoteVisit;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Feature/SalesQuotes/QuotePageFixtures.php';

/*
 * La página del cliente (0.92.0) no cruza negocios: el enlace de una cotización solo abre con el negocio que la mandó, y nada de lo que se
 * hace desde ella toca lo de otro.
 */

it('con la clave de otro negocio el enlace no abre, no cuenta ni cambia nada', function () {
    sqtSetup($this);
    $quote = sqtSent($this);
    $token = substr(sqpPath($this, $quote), -64);
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    [$site] = $this->connectedSite($other, 'otro.co');

    foreach ([$other->publicId(), $site->public_key] as $key) {
        $base = '/p/'.$key.'/cotizacion/'.$token;
        foreach (['', '/total?v=1', '/estado'] as $path) {
            $this->withHeader('User-Agent', SQP_PHONE)->get($base.$path)->assertNotFound()->assertDontSee('Pintar la casa');
        }
        foreach (['abierta', 'aceptar', 'codigo', 'pagar', 'pregunta', 'ahora-no', 'actualizar'] as $what) {
            $this->withHeader('User-Agent', SQP_PHONE)->post($base.'/'.$what, ['v' => 1, 'nombre' => 'Ana Ruiz', 'como' => 'toque'])->assertNotFound();
        }
    }
    expect(sqtNow($this, $quote)->status)->toBe('sent')->and(sqtHistory($quote))->toBe(['created', 'sent']);
});

it('lo que alguien firmó y espera su código no sirve en la cotización de otro negocio', function () {
    sqtSetup($this);
    bookingIn($this->ws, fn () => paidChat($this, $this->ana));
    $quote = sqtSent($this, ['verify' => true]);
    parse_str((string) parse_url((string) sqpSign($this, $quote)->headers->get('Location'), PHP_URL_QUERY), $to);
    $code = $this->mailer->dispatched[0]->secret;
    expect($code)->toMatch('/^\d{6}$/');

    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $theirs = bookingIn($other, function () use ($other) {
        $desk = app(QuoteDesk::class);

        return $desk->sent($desk->create(sqtInput(['verify' => true]), bookingContact($other, ['email' => 'luz@example.com', 'phone' => '+573009998877'])), 'whatsapp');
    });
    $path = '/p/'.$other->publicId().'/cotizacion/'.bookingIn($other, fn () => QuoteLink::token($theirs)).'/codigo';
    $this->withHeader('User-Agent', SQP_PHONE)->post($path, ['intento' => $to['codigo'], 'codigo' => $code])->assertStatus(422);
    expect(bookingIn($other, fn () => $theirs->refresh()->status))->toBe('sent')->and(sqtNow($this, $quote)->status)->toBe('sent');
});

it('ser del equipo de otro negocio no es ser del equipo de este', function () {
    sqtSetup($this);
    $quote = sqtSent($this);
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $cookie = app(QuoteVisit::class)->cookie(request(), $other);

    $this->withUnencryptedCookie($cookie->getName(), (string) $cookie->getValue());
    expect(sqpText(sqpOpen($this, $quote)))->not->toContain('Estás viendo lo que ve tu cliente');
});

it('lo que sigue a una aceptación no toca el lead ni avisa en otro negocio', function () {
    sqtSetup($this);
    $quote = sqtSent($this);
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $theirs = bookingIn($other, function () use ($other) {
        $pipeline = Pipelines::default($other->id);

        return Lead::query()->create(['workspace_id' => $other->id, 'contact_id' => bookingContact($other, ['email' => 'luz@example.com', 'phone' => '+573009998877'])->id, 'pipeline_id' => $pipeline->id,
            'stage' => Pipelines::firstOpen($pipeline), 'stage_changed_at' => now(), 'value_ws' => '10000']);
    });
    sqtDo($this, fn (QuoteDesk $d) => $d->opened($quote));
    $quote->forceFill(['lead_id' => $theirs->id, 'status' => 'accepted', 'accepted_at' => now(), 'accepted_by' => 'contact'])->saveQuietly();
    $before = Queue::pushed(DeliverTeamNotice::class)->count();

    FinishAcceptedQuote::dispatchSync($this->ws->id, $quote->id);
    FinishAcceptedQuote::dispatchSync($other->id, $quote->id);
    TellQuoteTeam::dispatchSync($other->id, $quote->id, 'accepted');
    expect((string) $theirs->refresh()->value_ws)->toBe('10000.00')->and(Queue::pushed(DeliverTeamNotice::class)->count())->toBe($before);
});
