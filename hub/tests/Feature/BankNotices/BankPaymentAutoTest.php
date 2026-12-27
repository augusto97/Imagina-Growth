<?php

use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Support\BankNoticePrivacy;
use App\Domain\Contacts\Support\ContactTables;
use App\Domain\Intelligence\Ai\Agent\Support\PaymentClaims;
use App\Domain\Messaging\Email\Mailbox\ForgetMail;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Feature\BankNotices\Support\BankNoticeFixtures;

uses(BankNoticeFixtures::class);

/*
 * Que se confirme solo, a quién se le avisa y qué se guarda (0.96.0, docs/diseno/correo-que-entra.md §5).
 */
beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
    $this->setUpBank();
    $this->knownBank();
    $this->marked = 0;
    Http::fake(['tienda.co/wp-json/*' => function () {
        $this->marked++;

        return Http::response(['ok' => true, 'data' => ['status' => 'processing', 'already' => false]]);
    }]);
    $this->shop = $this->connectedSite($this->ws)[0];
    ($this->in)(fn () => $this->shop->forceFill(['plugin_version' => '0.1.11'])->save());
    $this->ana = $this->person('Ana', 'Gómez');
    $this->paid = fn (string $name = 'GOMEZ ANA', string $amount = '$120.000', ?string $ref = null): BankPayment => $this->bank($this->notice($this->noticeText($name, $amount, $ref)));
    $this->sender = fn (): BankNoticeSender => ($this->in)(fn () => BankNoticeSender::query()->sole());
    $this->settings = fn (array $to, $user = null) => $this->actingAs($user ?? $this->owner)->patchJson("{$this->api}/bank-notices/senders/".($this->sender)()->publicId(), $to);
    $this->confirm = fn (BankPayment $p, string $kind, $target, array $more = []) => $this->actingAs($this->owner)->postJson("{$this->api}/bank-payments/{$p->publicId()}/confirm", $more + ['kind' => $kind, 'id' => $target->publicId()]);
    // Diez bien, seguidos.
    $this->ten = fn () => ($this->in)(function (): void {
        foreach (range(1, 10) as $i) {
            BankPayment::query()->create(['workspace_id' => $this->ws->id, 'sender_id' => ($this->sender)()->id, 'mail_key' => bin2hex(random_bytes(32)), 'state' => 'confirmed', 'domain' => 'banco.example', 'amount' => '1000.00', 'currency' => 'COP',
                'paid_at' => now()->subDays(3), 'sent_at' => now()->subDays(3), 'was_clear' => true, 'outcome' => 'paid', 'target_kind' => 'order', 'resolved_at' => now()->subDays(2)->addMinutes($i)]);
        }
    });
    $this->on = function (): void {
        ($this->ten)();
        ($this->settings)(['auto_confirm' => true])->assertOk();
    };
    $this->told = fn (string $kind) => ($this->in)(fn () => Notice::query()->where('kind', $kind)->orderBy('id')->get());
});

it('nace apagado, se ofrece después de diez bien confirmados y lo prende quien administra', function () {
    $auto = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/bank-notices")->assertOk()->json('senders.0.auto');
    expect($auto())->toMatchArray(['on' => false, 'offer' => 'counting', 'streak' => 0, 'needed' => 10, 'cap' => '500000.00']);
    ($this->settings)(['auto_confirm' => true])->assertStatus(422)->assertJsonPath('errors.auto_confirm.0', 'Primero confirma 10 pagos seguidos de este banco sin corregir ninguno.');

    ($this->ten)();
    expect($auto()['offer'])->toBe('ready');
    ($this->settings)(['auto_confirm' => true], $this->addMember($this->ws, WorkspaceRole::Marketing))->assertForbidden();
    ($this->settings)(['auto_confirm' => true, 'auto_cap' => 200000])->assertOk()->assertJsonPath('data.auto.on', true)->assertJsonPath('data.auto.cap', '200000.00');
    expect(($this->sender)()->auto_by)->toBe($this->owner->id);
});

it('confirma solo el que no deja ninguna duda, y dice que lo hizo la app', function () {
    ($this->on)();
    $order = $this->order($this->ana, '120000', '1042');
    $payment = ($this->paid)();
    expect($payment->refresh()->only(['state', 'auto', 'was_clear', 'resolved_by', 'target_id']))->toBe(['state' => 'confirmed', 'auto' => true, 'was_clear' => true, 'resolved_by' => null, 'target_id' => $order->id])
        ->and($this->marked)->toBe(1)
        ->and(($this->told)('payment.bank')->sole()->body)->toBe('Se confirmó solo: Pedido #1042 de Ana Gómez.');
});

it('con cualquier duda espera a una persona', function (Closure $arrange) {
    ($this->on)();
    $payment = $arrange->call($this);
    expect($payment->refresh()->state)->toBe('open')->and($this->marked)->toBe(0);
})->with([
    'sin prenderlo' => [function () {
        ($this->settings)(['auto_confirm' => false])->assertOk();
        $this->order($this->ana, '120000', (string) random_int(2000, 9999));

        return ($this->paid)();
    }],
    'por encima del tope' => [function () {
        $this->order($this->ana, '900000', (string) random_int(2000, 9999));

        return ($this->paid)(amount: '$900.000');
    }],
    'el nombre solo se parece' => [function () {
        $this->order($this->ana, '120000', (string) random_int(2000, 9999));

        return ($this->paid)('A. GOMEZ');
    }],
    'paga otra persona' => [function () {
        $this->order($this->ana, '120000', (string) random_int(2000, 9999));

        return ($this->paid)('PEDRO RUIZ');
    }],
    'otro espera lo mismo' => [function () {
        $this->order($this->ana, '120000', (string) random_int(2000, 9999));
        $this->order($this->person('Luis', 'Pérez'), '120000', (string) random_int(2000, 9999));

        return ($this->paid)();
    }],
    'esa misma persona debe otra cosa parecida' => [function () {
        $this->order($this->ana, '120000', (string) random_int(2000, 9999));
        $this->order($this->ana, '125000', (string) random_int(2000, 9999));

        return ($this->paid)();
    }],
    'llegó de menos' => [function () {
        $this->order($this->ana, '125000', (string) random_int(2000, 9999));

        return ($this->paid)();
    }],
    'llegaron dos por lo mismo' => [function () {
        ($this->paid)('PEDRO RUIZ', ref: 'M1111111');
        $this->order($this->ana, '120000', (string) random_int(2000, 9999));

        return ($this->paid)(ref: 'M2222222');
    }],
    'el banco no dice a quién le escribe' => [function () {
        ($this->in)(fn () => ($this->sender)()->forceFill(['recipients' => ['otro@tienda.co']])->save());
        ($this->in)(fn () => DB::table('bank_payments')->update(['to_proven' => false]));
        $this->order($this->ana, '120000', (string) random_int(2000, 9999));
        $payment = ($this->paid)();
        // Iba a otra dirección: ni siquiera se lee.
        expect($payment->state)->toBe('unread');
        ($this->in)(fn () => $payment->forceFill(['state' => 'open'])->save());

        return $payment;
    }],
    'es de hace días' => [function () {
        $this->order($this->ana, '120000', (string) random_int(2000, 9999));

        return $this->bank($this->notice($this->noticeText('GOMEZ ANA', '$120.000', at: now('America/Bogota')->subDays(3)->format('d/m/Y H:i'))));
    }],
]);

it('si alguien suelta uno que se confirmó solo, se apaga, lo dice, y la cuenta empieza otra vez', function () {
    ($this->on)();
    $this->order($this->ana, '120000', '1042');
    $payment = ($this->paid)();
    $this->travel(5)->minutes();
    $this->actingAs($this->owner)->postJson("{$this->api}/bank-payments/{$payment->publicId()}/undo")->assertOk()->assertJsonPath('was_auto', true)->assertJsonPath('stays', 'order');
    $auto = $this->getJson("{$this->api}/bank-notices")->json('senders.0.auto');
    expect($auto)->toMatchArray(['on' => false, 'offer' => 'counting', 'streak' => 0, 'off_reason' => 'undone'])
        ->and(($this->told)('payment.bank_auto_off')->sole()->title)->toBe('Los pagos de Banco de Ejemplo ya no se confirman solos');
});

it('confirmar en otra parte lo que la app propuso también cuenta como equivocación', function () {
    ($this->ten)();
    $this->order($this->ana, '120000', (string) random_int(2000, 9999));
    $other = $this->order($this->person('Luis', 'Pérez'), '120500', (string) random_int(2000, 9999));
    $this->travel(1)->minutes();
    ($this->confirm)(($this->paid)(), 'order', $other, ['as' => 'whole'])->assertOk();
    expect($this->getJson("{$this->api}/bank-notices")->json('senders.0.auto'))->toMatchArray(['offer' => 'counting', 'streak' => 0]);
});

it('le avisa a quien administra con el nombre, y a quien atiende el chat sin él', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->order($this->ana, '120000', '1042');
    $chat = $this->chatOf($this->ana);
    ($this->in)(fn () => $chat->forceFill(['assignee_id' => $agent->id])->save());
    $payment = ($this->paid)('GOMEZ RUIZ ANA');
    $sent = ($this->told)('payment.bank')->keyBy('user_id');
    expect($sent)->toHaveCount(2)
        ->and($sent[$this->owner->id]->only(['title', 'body']))->toBe(['title' => 'Llegaron $120.000 de GOMEZ RUIZ ANA', 'body' => 'Parece ser: Pedido #1042 de Ana Gómez. Confírmalo con un toque.'])
        ->and($sent[$this->owner->id]->url)->toEndWith('/cobros/banco?pago='.$payment->publicId())
        ->and($sent[$agent->id]->title)->toBe('Llegaron $120.000')->and($sent[$agent->id]->url)->toEndWith('/bandeja/'.$chat->publicId());
});

it('sale en «Para hoy» a quien lo puede confirmar', function () {
    $brief = fn ($user) => collect($this->actingAs($user)->getJson("{$this->api}/home/brief")->assertOk()->json('points'))->firstWhere('key', 'bank_payments');
    expect($brief($this->owner))->toBeNull();
    $payment = ($this->paid)();
    expect($brief($this->owner))->toMatchArray(['title' => '1 pago del banco por confirmar', 'why' => 'Llegaron $120.000. Quien pagó sigue esperando que le confirmes.'])
        ->and($brief($this->owner)['fix']['to'])->toBe('cobros/banco?pago='.$payment->publicId());
});

it('el agente no puede decir que el banco avisó', function (string $says) {
    expect(PaymentClaims::confirms($says))->toBeTrue();
})->with(['El banco ya nos avisó de tu transferencia.', '¡Listo! Nuestro banco confirmó el abono.', 'Tu banco ya lo reportó.']);

it('si la persona pide borrar sus datos queda el pago sin su nombre; y todo se borra a su tiempo', function () {
    expect(ContactTables::MOVE)->toContain('bank_payments');
    $order = $this->order($this->ana, '120000', '1042');
    $this->chatOf($this->ana);
    $payment = ($this->paid)('GOMEZ RUIZ ANA', ref: 'M7777777');
    ($this->confirm)($payment, 'order', $order)->assertOk();
    $lost = ($this->paid)('NADIE CONOCIDO', '$33.000');

    // El correo se queda mientras alguien pueda necesitar comprobarlo.
    $mails = fn (): int => ($this->in)(fn () => InboundEmail::query()->where('reason', 'bank_notice')->count());
    ForgetMail::expired(now()->addDays(31)->toImmutable(), 730);
    expect($mails())->toBeGreaterThanOrEqual(2);
    BankNoticePrivacy::expire(now()->addDays(31)->toImmutable(), 730);
    expect($payment->refresh()->inbound_email_id)->toBeNull()->and($payment->payer)->toBe('GOMEZ RUIZ ANA')->and($lost->refresh()->inbound_email_id)->not->toBeNull();

    expect(json_encode(($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->ana)), JSON_UNESCAPED_UNICODE))->toContain('GOMEZ RUIZ ANA');
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->ana, $this->owner->id));
    expect($payment->refresh()->only(['state', 'amount', 'payer', 'reference', 'reference_bidx', 'target_label', 'contact_id']))
        ->toBe(['state' => 'confirmed', 'amount' => '120000.00', 'payer' => null, 'reference' => null, 'reference_bidx' => null, 'target_label' => null, 'contact_id' => null])
        ->and(($this->told)('payment.bank')->where('subject_id', $payment->id))->toBeEmpty();

    BankNoticePrivacy::expire(now()->addDays(366)->toImmutable(), 730);
    expect(BankPayment::withoutWorkspaceScope()->find($lost->id))->toBeNull()->and(BankPayment::withoutWorkspaceScope()->find($payment->id))->not->toBeNull()
        ->and(InboundEmail::withoutWorkspaceScope()->find($lost->inbound_email_id))->toBeNull();
});
