<?php

use App\Domain\BankNotices\Matching\PaymentMatcher;
use App\Domain\BankNotices\Matching\PaymentTargets;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\BankNotices\Support\BankNoticeFixtures;

uses(BankNoticeFixtures::class);

/*
 * Los avisos del banco no se cruzan entre negocios (0.96.0): ni lo que se enseñó, ni los pagos, ni con qué se comparan.
 */
beforeEach(function () {
    $this->setUpBank();
    $this->knownBank();
    $this->ana = $this->person('Ana', 'Gómez');
    $this->order = $this->order($this->ana, '120000', '1042');
    $this->payment = $this->bank($this->notice($this->noticeText('GOMEZ ANA', '$120.000')));
    $this->boss = $this->userWith2fa();
    $this->them = $this->workspaceFor($this->boss, 'Otro negocio');
    $this->them->forceFill(['currency' => 'COP'])->save();
    $this->inThem = fn (Closure $do) => app(CurrentWorkspace::class)->run($this->them, $do);
    $this->theirs = '/api/w/'.$this->them->publicId();
    $this->sender = ($this->in)(fn () => BankNoticeSender::query()->sole());
});

it('otro negocio no ve, no confirma ni cambia nada de esto', function () {
    $id = $this->payment->publicId();
    $this->actingAs($this->boss);
    $this->getJson("{$this->theirs}/bank-payments")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("{$this->theirs}/bank-notices")->assertOk()->assertJsonPath('senders', [])->assertJsonPath('waiting', [])->assertJsonPath('boxes', []);
    foreach ([['get', "bank-payments/{$id}"], ['get', "bank-payments/{$id}/search?q=ana"], ['post', "bank-payments/{$id}/undo"], ['post', "bank-payments/{$id}/dismiss", ['reason' => 'not_sale']], ['post', "bank-payments/{$id}/reopen"],
        ['post', "bank-payments/{$id}/confirm", ['kind' => 'order', 'id' => $this->order->publicId()]], ['get', "bank-notices/payments/{$id}/words"], ['post', "bank-notices/payments/{$id}/ignore"], ['delete', "bank-notices/payments/{$id}"],
        ['patch', "bank-notices/senders/{$this->sender->publicId()}", ['name' => 'Otro']], ['delete', "bank-notices/senders/{$this->sender->publicId()}"]] as $call) {
        [$verb, $path, $body] = $call + [2 => []];
        $this->json($verb, "{$this->theirs}/{$path}", $body)->assertNotFound();
    }
    // Quien no es del negocio tampoco entra por el suyo.
    $this->getJson("{$this->api}/bank-payments")->assertNotFound();
    expect($this->payment->refresh()->state)->toBe('open')->and(DB::table('bank_notice_senders')->count())->toBe(1);
});

it('un pago solo se compara y se confirma con lo del mismo negocio', function () {
    $copy = ($this->inThem)(fn () => BankPayment::query()->create(['workspace_id' => $this->them->id, 'mail_key' => bin2hex(random_bytes(32)), 'state' => 'open', 'domain' => 'banco.example', 'amount' => '120000.00',
        'currency' => 'COP', 'payer' => 'GOMEZ ANA', 'paid_at' => now(), 'sent_at' => now()]));
    ($this->inThem)(function () use ($copy): void {
        expect(PaymentMatcher::for($this->them->id, $copy)->match($copy)->candidates)->toBe([])
            ->and(PaymentTargets::find($this->them->id, 'order', $this->order->id, 'COP'))->toBeNull();
    });
    $this->actingAs($this->boss)->postJson("{$this->theirs}/bank-payments/{$copy->publicId()}/confirm", ['kind' => 'order', 'id' => $this->order->publicId()])->assertNotFound();
    $this->getJson("{$this->theirs}/bank-payments/{$copy->publicId()}/search?q=1042")->assertOk()->assertJsonCount(0, 'data');
});
