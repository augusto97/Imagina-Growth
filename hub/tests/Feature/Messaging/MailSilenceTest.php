<?php

use App\Domain\Agency\Alerts\AlertStates;
use App\Domain\Agency\Alerts\AlertWords;
use App\Domain\Agency\Models\AgencyAlert;
use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Billing\Platform\PlatformAlerts;
use App\Domain\Billing\Platform\PlatformIssues;
use App\Domain\Bookings\Models\BookingAvailability;
use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\Feature\Agency\AgencyWorld;
use Tests\Feature\Messaging\Support\MailboxFixtures;

/*
 * «Dejaron de llegar los correos» (0.96.0, docs/diseno/correo-que-entra.md §2): el dueño lo sabe una vez, con la causa más probable y con qué
 * probarlo. El 24 de septiembre de 2026 es jueves y en Colombia no hay festivos ese mes; el lunes 12 de octubre sí.
 */

uses(MailboxFixtures::class);

beforeEach(function () {
    $this->setUpMailbox();
    config(['igr-messaging.inbound_mail.via' => 'door', 'mail.default' => 'array', 'mail.from.address' => 'no-responder@growth.test', 'mail.from.name' => 'Imagina Growth']);
    config(['igr-messaging.inbound_mail.ready_for' => Reception::mark()]);
    Mail::fake();
    // Le llegó algo cada día hábil entre esas fechas, a las 3 de la tarde.
    $this->wrote = function (string $from, string $to, ?InboundMailbox $box = null, array $weekdays = [1, 2, 3, 4, 5]): void {
        $box ??= $this->box;
        for ($day = CarbonImmutable::parse($from.' 15:00', 'America/Bogota'); $day->toDateString() <= $to; $day = $day->addDay()) {
            if (in_array($day->dayOfWeekIso, $weekdays, true)) {
                InboundEmail::withoutWorkspaceScope()->forceCreate(['workspace_id' => $box->workspace_id, 'mailbox_id' => $box->id, 'mail_key' => hash('sha256', Str::random()), 'size' => 900,
                    'stored' => false, 'state' => InboundEmail::CHAT, 'received_at' => $day->utc()]);
                $last = $day->utc();
            }
        }
        InboundMailbox::withoutWorkspaceScope()->whereKey($box->id)->update(['verified_at' => CarbonImmutable::parse($from.' 15:00', 'America/Bogota')->utc(), 'last_received_at' => $last ?? null]);
    };
    $this->at = function (string $when): void {
        $this->travelTo(CarbonImmutable::parse($when, 'America/Bogota'));
        $this->artisan('igr:mail:silence')->assertSuccessful();
    };
    $this->told = fn (string $state = 'mail_quiet'): int => Mail::sent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m): bool => $m->state === $state)->count();
    $this->problem = fn (): ?string => $this->mailbox->refresh()->problem;
});

/** Otro negocio de la misma plataforma, con su dirección. */
function mailSilenceNeighbor($test, string $address = 'hola@otra.co'): InboundMailbox
{
    $ws = $test->workspaceFor($test->userWith2fa(), 'Otra Tienda');

    return app(CurrentWorkspace::class)->run($ws, fn () => Mailboxes::create($ws, 'Hola', $address, 'other'));
}

it('lo dice una vez, en la app y por correo, con la causa más probable y a dónde ir a probarlo', function () {
    $this->box->forceFill(['provider' => 'gmail'])->save();
    ($this->wrote)('2026-08-27', '2026-09-21');
    ($this->at)('2026-09-23 10:00');            // solo falta el martes completo
    ($this->at)('2026-09-24 07:30');            // ya faltan dos, pero es muy temprano
    expect(($this->problem)())->toBeNull()->and(($this->told)())->toBe(0);

    ($this->at)('2026-09-24 09:20');
    expect(($this->problem)())->toBe(ChannelFault::QUIET)->and(($this->told)())->toBe(1);
    Mail::assertSent(ConnectionAlertMail::class, function (ConnectionAlertMail $m): bool {
        expect($m->envelope()->subject)->toContain('Dejaron de llegar los correos de ventas@tienda.co');
        $html = $m->render();
        expect($html)->toContain('lunes 21 de septiembre', 'Reenvío y correo POP/IMAP', 'Probar ahora', 'conexiones?tarjeta=email&amp;correo=recibir')->not->toContain('campañas');

        return $m->hasTo($this->owner->email);
    });
    $notice = Notice::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->where('user_id', $this->owner->id)->sole();
    expect($notice->title)->toBe('Dejaron de llegar los correos de ventas@tienda.co')->and($notice->body)->toContain('lunes 21 de septiembre')->and($notice->url)->toContain('conexiones?tarjeta=email&correo=recibir');

    // En Conexiones y en el Inicio, con el botón que lleva a probarlo.
    $this->actingAs($this->owner)->getJson("{$this->api}/mailboxes")->assertJsonPath('data.0.problem.code', 'quiet')
        ->assertJsonPath('data.0.problem.message', fn (string $m): bool => str_contains($m, 'lunes 21 de septiembre'));
    $this->getJson("{$this->api}/connections/alerts")->assertJsonPath('data.0.state', 'mail_quiet')->assertJsonPath('data.0.subject', 'email')->assertJsonPath('data.0.name', 'ventas@tienda.co');

    // Y no lo repite.
    ($this->at)('2026-09-24 15:20');
    ($this->at)('2026-09-30 09:20');
    expect(($this->told)())->toBe(1);
});

it('ni un domingo, ni un festivo, ni el fin de año', function () {
    ($this->wrote)('2026-09-14', '2026-10-09');
    foreach (['2026-10-11 10:00', '2026-10-12 10:00', '2026-10-13 10:00', '2026-10-14 10:00'] as $when) {
        ($this->at)($when);  // domingo, lunes festivo, martes y miércoles: solo falta el martes completo
    }
    expect(($this->told)())->toBe(0);
    ($this->at)('2026-10-15 10:00');
    expect(($this->told)())->toBe(1);
});

it('a fin de año casi todo cierra: se espera a que el negocio vuelva', function () {
    ($this->wrote)('2026-11-25', '2026-12-22');
    foreach (['2026-12-24 10:00', '2026-12-26 10:00', '2026-12-30 10:00', '2027-01-04 10:00'] as $when) {
        ($this->at)($when);
    }
    expect(($this->told)())->toBe(0); // hasta aquí falta completo el 23 de diciembre
    ($this->at)('2027-01-05 10:00');  // y el lunes 4 de enero
    expect(($this->told)())->toBe(1);
});

it('los días que el negocio marcó como cerrados en la agenda no cuentan', function () {
    ($this->wrote)('2026-08-27', '2026-09-21');
    ($this->in)(fn () => BookingAvailability::query()->forceCreate(['workspace_id' => $this->ws->id, 'staff_id' => null, 'weekday' => 1, 'start_time' => '08:00', 'end_time' => '17:00', 'exceptions' => [['date' => '2026-09-22', 'closed' => true], ['date' => '2026-09-23', 'closed' => true]]]));
    ($this->at)('2026-09-24 10:00');
    expect(($this->told)())->toBe(0);
});

it('la que recibe de vez en cuando, la que lleva poco y la de un negocio cerrado no avisan', function () {
    ($this->wrote)('2026-08-27', '2026-09-15', weekdays: [2, 4]);
    $new = ($this->in)(fn () => Mailboxes::create($this->ws, 'Pedidos', 'pedidos@tienda.co', 'other'));
    ($this->wrote)('2026-09-09', '2026-09-18', $new);
    $closed = mailSilenceNeighbor($this);
    ($this->wrote)('2026-08-27', '2026-09-18', $closed);
    Workspace::query()->whereKey($closed->workspace_id)->update(['closed_at' => now()]);
    ($this->at)('2026-09-24 10:00');
    expect(($this->told)())->toBe(0);
});

it('si a nadie le llega nada, falla la plataforma: lo sabe quien la administra y no los negocios', function () {
    $other = mailSilenceNeighbor($this);
    ($this->wrote)('2026-08-27', '2026-09-21');
    ($this->wrote)('2026-08-27', '2026-09-21', $other, [1, 2, 3, 4, 5, 6]);
    ($this->at)('2026-09-24 10:00');
    expect(($this->told)())->toBe(0)
        ->and(array_column(app(PlatformAlerts::class)->current(), 'key'))->toContain(PlatformAlerts::MAIL)
        ->and(collect(app(InstallationDoctor::class)->run())->firstWhere('key', 'email.inbound'))->status->toBe('error')->detail->toContain('Desde el martes 22 de septiembre', 'MX');

    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $since = fn (): ?string => collect($this->actingAs($admin)->getJson('/api/platform/settings')->assertOk()->json('sections'))->firstWhere('key', 'inbound')['info']['silent_since'];
    expect($since())->toStartWith('2026-09-22');

    // Al otro le vuelve a llegar: la plataforma funciona y el problema es de este.
    $this->arrives($this->mail('Hola'), $other);
    expect($since())->toBeNull()->and(array_column(app(PlatformAlerts::class)->current(), 'key'))->not->toContain(PlatformAlerts::MAIL);
    ($this->at)('2026-09-24 11:00');
    expect(($this->told)())->toBe(1)->and(($this->problem)())->toBe('quiet');
});

it('dos direcciones del mismo negocio que se callan a la vez son del negocio: sin otra que reciba, igual se avisa', function () {
    $second = ($this->in)(fn () => Mailboxes::create($this->ws, 'Soporte', 'soporte@tienda.co', 'm365'));
    ($this->wrote)('2026-08-27', '2026-09-21');
    ($this->wrote)('2026-08-27', '2026-09-21', $second);
    ($this->at)('2026-09-24 10:00');
    expect(($this->told)())->toBe(2)->and(Mailboxes::account($second)?->problem)->toBe('quiet');
});

it('con la recepción de la plataforma dañada no se le echa la culpa al reenvío', function () {
    ($this->wrote)('2026-08-27', '2026-09-21');
    cache()->forever('igr:mail:door', ['last_at' => null, 'refused' => ['reason' => 'signature', 'at' => now()->toIso8601String()]]);
    ($this->at)('2026-09-24 10:00');
    expect(($this->told)())->toBe(0)->and(array_column(app(PlatformAlerts::class)->current(), 'key'))->toContain(PlatformAlerts::MAIL);

    cache()->forget('igr:mail:door');
    config(['igr-messaging.inbound_mail.ready_for' => null]); // cambiaron el dominio y falta prepararlo
    ($this->at)('2026-09-24 11:00');
    expect(($this->told)())->toBe(0);
});

it('se quita sola cuando vuelve uno reenviado, aunque sea spam; uno mandado directo a la dirección de la app no prueba nada', function () {
    ($this->wrote)('2026-08-27', '2026-09-21');
    ($this->at)('2026-09-24 10:00');
    $address = Mailboxes::address($this->box);

    $direct = (new Email)->from('ana@cliente.example')->to($address)->subject('Prueba')->text('Directo')->date(now()->toImmutable());
    app(ReceiveEmail::class)->accept($direct->toString(), [$address]);
    expect(($this->problem)())->toBe('quiet')->and(($this->told)('mail_back'))->toBe(0);

    app(ReceiveEmail::class)->accept($this->mail('Compra ya', 'Premios <x@rifas.example>'), [$address], spam: true);
    expect(($this->problem)())->toBeNull()->and(($this->told)('mail_back'))->toBe(1);
    Mail::assertSent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m): bool => $m->state === 'mail_back' && str_contains($m->render(), 'ventas@tienda.co'));
    $this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->assertJsonPath('data', []);

    $this->arrives($this->mail('Hola'));
    expect(($this->told)('mail_back'))->toBe(1);
});

it('dice la causa según dónde esté el buzón', function (string $provider, string $says) {
    ($this->wrote)('2026-08-27', '2026-09-21');
    $this->box->refresh()->forceFill(['provider' => $provider])->save();
    $message = ($this->in)(fn () => ChannelFault::message($this->mailbox, ChannelFault::QUIET));
    expect($message)->toContain('lunes 21 de septiembre', $says)->and(mb_strlen($message))->toBeLessThanOrEqual(300);
})->with([
    'Gmail' => ['gmail', 'Reenvío y correo POP/IMAP'],
    'Google Workspace' => ['workspace', 'Google Workspace'],
    'Outlook' => ['outlook', 'Reenvío e IMAP'],
    'Microsoft 365' => ['m365', 'Microsoft 365'],
    'otro' => ['other', 'hosting'],
]);

it('en el chat se sigue respondiendo como siempre, y a quien ayuda se le dice qué pasó', function () {
    $this->arrives($this->mail('¿Cuánto cuesta?'));
    ($this->in)(fn () => $this->mailbox->forceFill(['problem' => 'quiet', 'problem_since' => now()])->save());
    $chat = $this->mailChats()->sole();
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}")->assertOk()->assertJsonPath('data.account.problem', null);
    $this->answersMail($chat, 'Vale $40.000')->assertSuccessful();
    expect($this->sentCount())->toBe(1)->and(($this->problem)())->toBe('quiet'); // que la respuesta salga no dice que los correos lleguen

    $row = collect(app(PlatformIssues::class)->all())->firstWhere('key', 'channel:'.$this->mailbox->publicId());
    expect($row['title'])->toBe('Dejaron de llegar correos a una dirección del negocio')->and($row['detail'])->toContain('reenvío');
});

it('quitarla y volver a conectarla empieza de cero: ni el aviso viejo ni uno nuevo por los días que estuvo quitada', function () {
    ($this->wrote)('2026-08-27', '2026-09-21');
    ($this->at)('2026-09-24 10:00');
    $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$this->mailbox->publicId()}")->assertOk();
    $this->postJson("{$this->api}/mailboxes", ['public_address' => 'ventas@tienda.co', 'name' => 'Ventas', 'provider' => 'gmail'])->assertOk()->assertJsonPath('data.problem', null);
    ($this->at)('2026-09-25 10:00');
    expect(($this->told)())->toBe(1)->and(($this->problem)())->toBeNull();
});

it('si se cambia por otra dirección, lo que se sabía era de la anterior', function () {
    ($this->wrote)('2026-08-27', '2026-09-21');
    ($this->at)('2026-09-24 10:00');
    $url = "{$this->api}/mailboxes/{$this->box->publicId()}";
    $this->actingAs($this->owner)->patchJson($url, ['name' => 'Pedidos'])->assertOk()->assertJsonPath('data.problem.code', 'quiet');
    $this->patchJson($url, ['public_address' => 'pedidos@tienda.co', 'provider' => 'other'])->assertOk()->assertJsonPath('data.problem', null)->assertJsonPath('data.verified_at', null);
    ($this->at)('2026-09-25 10:00');
    expect(($this->told)())->toBe(1)->and(($this->problem)())->toBeNull();
});

it('si el negocio es de una agencia, ella también se entera, y de que volvió', function () {
    $this->ws->forceFill(['account_id' => AgencyWorld::make($this)->agency->id, 'slug' => 'tienda-de-la-agencia'])->save();
    ($this->wrote)('2026-08-27', '2026-09-21');
    ($this->at)('2026-09-24 10:00');
    $alert = AgencyAlert::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->sole();
    expect(AlertWords::sentence($alert, true))->toBe('Dejaron de llegar los correos de ventas@tienda.co')->and(AlertWords::sentence($alert, false))->toBe('Vuelven a llegar los correos de ventas@tienda.co')
        ->and(AlertStates::of(AgencyAlert::withoutWorkspaceScope()->get())[$alert->id])->toBe(AlertStates::DOWN);

    $this->arrives($this->mail('Hola'));
    expect(AlertStates::of(AgencyAlert::withoutWorkspaceScope()->get())[$alert->id])->toBe(AlertStates::BACK);
});
