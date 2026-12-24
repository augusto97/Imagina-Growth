<?php

declare(strict_types=1);

use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Mail\MorningNoticeMail;
use App\Domain\Home\Morning\DailySummary;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Home\Support\BriefFixtures;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class, BriefFixtures::class);

/*
 * El resumen de cada mañana (0.89.0, docs/diseno/se-mantiene-solo.md §2.2): cómo fue ayer y los mismos puntos de «Para hoy» que tocan. Un
 * punto se avisa una vez; sin nada nuevo ni movimiento, silencio; y nunca más de uno al día por persona y negocio.
 */

beforeEach(function () {
    config(['mail.default' => 'array', 'mail.from.address' => 'no-responder@imagina.test', 'mail.from.name' => 'Imagina Growth', 'app.url' => 'https://growth.test']);
    $this->travelTo(CarbonImmutable::parse('2026-11-18 07:09', 'America/Bogota'));    // miércoles
    Mail::fake();
    $this->dispatcher = FakeMessageDispatcher::install();
    $this->push = FakePushNotifier::install();
    $this->strategyWorld(site: false, channels: []);
    $this->owner->forceFill(['name' => 'Lucía Pérez'])->save();
    $this->ws->forceFill(['name' => 'Clínica Sonrisa'])->save();
    $this->panel = 'https://growth.test/w/'.$this->ws->publicId();
});

/** Una vuelta del programador a esa hora de Colombia. */
function morningAt($t, ?string $at = null): void
{
    if ($at !== null) {
        $t->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));
    }
    $t->artisan('igr:home:daily-summary')->assertSuccessful();
}

/** Los correos que le llegaron a esa persona. @return list<MorningNoticeMail> */
function morningMails($t, ?User $to = null): array
{
    return Mail::sent(MorningNoticeMail::class, fn (MorningNoticeMail $mail) => $mail->hasTo(($to ?? $t->owner)->email))->values()->all();
}

/** Chats que atendió la IA ese día; `$alone` los resolvió sin el equipo. */
function morningChats($t, string $day, int $chats, int $alone): void
{
    foreach (range(1, $chats) as $i) {
        DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $t->ws->id, 'conversation_id' => strtoupper((string) Str::ulid()), 'mode' => 'auto',
            'status' => $i <= $alone ? 'replied' : 'handoff', 'is_test' => false, 'created_at' => $at = CarbonImmutable::parse($day.' 15:00', 'America/Bogota')->utc(), 'updated_at' => $at]);
    }
}

/** Un chat sin responder desde esa hora. Devuelve su ID. */
function morningWaiting($t, string $since): string
{
    $at = CarbonImmutable::parse($since, 'America/Bogota')->utc();
    $contact = strtoupper((string) Str::ulid());
    DB::table('contacts')->insert(['id' => $contact, 'workspace_id' => $t->ws->id, 'created_at' => $at, 'updated_at' => $at]);
    DB::table('conversations')->insert(['id' => $id = strtoupper((string) Str::ulid()), 'workspace_id' => $t->ws->id, 'contact_id' => $contact, 'channel_account_id' => $t->channelId ??= $t->channel('whatsapp'),
        'status' => 'open', 'ai_mode' => 'auto', 'ai_hold' => 'handoff', 'awaiting_since' => $at, 'last_inbound_at' => $at, 'last_message_at' => $at, 'created_at' => $at, 'updated_at' => $at]);

    return $id;
}

/** «Mis avisos» de esa persona. @param array<string, mixed> $daily */
function morningPrefs($t, array $daily, ?User $user = null, ?string $phone = null): void
{
    $t->actingAs($user ?? $t->owner)->putJson("/api/w/{$t->ws->publicId()}/notices/preferences", ['settings' => ['daily_summary' => $daily]] + ($phone !== null ? ['phone' => $phone] : []))->assertOk();
}

it('lleva los mismos puntos del Inicio, en su orden y con su botón, y dice cuántos más quedan', function () {
    $this->onlyPoints([
        $this->point('review', 'agent', BriefPoint::IMPROVE, to: 'bandeja/agente'),
        $this->point('insight:ins_1', 'insights', BriefPoint::GAIN, kind: 'campaign', money: 300_000, title: '49 clientes valiosos llevan más de lo normal sin comprar',
            payload: ['segments' => ['sg_1'], 'about' => 'el grupo', 'email' => 'winback_1']),
        $this->point('agent_questions', 'agent', BriefPoint::GAIN, kind: 'answer', payload: ['question' => 'aqs_1'], title: 'Tu agente tiene 2 preguntas para ti'),
        $this->point('contact_leads', 'money', BriefPoint::LOSING, to: 'hoy?ver=embudo', title: '9 posibles clientes por atender hoy', magnitude: 9),
    ]);
    morningAt($this);

    $home = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json('today');
    $mail = morningMails($this)[0];
    $mail->assertHasSubject('9 posibles clientes por atender hoy y 2 cosas más · Clínica Sonrisa');
    $mail->assertSeeInOrderInHtml(array_merge(['Buenos días, Lucía'], ...array_map(fn (array $p) => [$p['title'], $p['why'], $p['action']], $home['points'])));
    $html = $mail->render();
    // Lo que se arregla en su propia pantalla va directo; lo demás abre el punto en el Inicio.
    expect($html)->toContain('href="'.$this->panel.'/hoy?ver=embudo"')
        ->toContain('href="'.$this->panel.'?punto=agent_questions"')
        ->toContain('href="'.$this->panel.'?punto=insight%3Ains_1"')
        ->toContain('Queda 1 pendiente más en tu Inicio')
        ->not->toContain('Punto review');
    // Nadie más recibe nada por otro lado: así viene de fábrica.
    expect($this->push->sent)->toBe([])->and($this->dispatcher->dispatched)->toBe([]);
});

it('con las fuentes de verdad, un negocio nuevo recibe el paso que en su Inicio le muestra la tarjeta de la configuración, y una sola vez', function () {
    morningAt($this);
    $home = fn (): array => $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json();
    expect($home()['setup']['visible'])->toBeTrue()->and($home()['today']['points'])->toBe([]);
    $mail = morningMails($this)[0];
    $mail->assertSeeInOrderInText(['Buenos días, Lucía', 'Conecta tu web']);
    $mail->assertDontSeeInText('la IA atendió');
    expect($mail->render())->toContain('href="'.$this->panel.'/configurar?paso=connect"');

    morningAt($this, '2026-11-19 07:09');
    expect(morningMails($this))->toHaveCount(1);

    // Con la configuración terminada y sin web, lo dice la lista.
    $this->inWs(fn () => WorkspaceOnboarding::query()->create(['completed_at' => now()]));
    expect(array_column($home()['today']['points'], 'title'))->toBe(['Conecta tu web']);
});

it('un punto se avisa una vez: vuelve si empeoró la mitad más o a los 7 días, y mientras tanto calla', function () {
    $count = 10.0;
    $this->onlyPoints(function () use (&$count): array {
        return [$this->point('cobros', 'money', BriefPoint::LOSING, magnitude: $count, title: (int) $count.' cobros sin pagar')];
    });
    morningAt($this);
    expect(morningMails($this))->toHaveCount(1);

    $count = 14.0;                                                                    // creció, pero no la mitad
    morningAt($this, '2026-11-19 07:09');
    expect(morningMails($this))->toHaveCount(1);

    $count = 15.0;
    morningAt($this, '2026-11-20 07:09');
    expect(morningMails($this))->toHaveCount(2);

    foreach (range(21, 26) as $day) {
        morningAt($this, "2026-11-{$day} 07:09");
    }
    expect(morningMails($this))->toHaveCount(2);
    morningAt($this, '2026-11-27 07:09');                                             // una semana después de la última vez
    expect(morningMails($this))->toHaveCount(3);
});

it('sin nada nuevo ni movimiento no llega nada; con movimiento cuenta ayer y lo que sigue pendiente', function () {
    $this->onlyPoints([]);
    morningAt($this);
    expect(morningMails($this))->toBe([]);

    $this->onlyPoints([$this->point('cobros', 'money', BriefPoint::LOSING, title: '3 cobros sin pagar'), $this->point('review', 'agent')]);
    morningAt($this, '2026-11-19 07:09');
    morningChats($this, '2026-11-19', 12, 9);
    morningAt($this, '2026-11-20 07:09');

    $mail = morningMails($this)[1];
    $mail->assertHasSubject('Así fue ayer · Clínica Sonrisa');
    $mail->assertSeeInText('Ayer la IA atendió 12 chats y resolvió sola 9.');
    $mail->assertSeeInText('Tienes 2 pendientes en tu Inicio.');
    $mail->assertDontSeeInText('3 cobros sin pagar');
});

it('nunca más de uno al día por persona, aunque corra dos veces, cambie la hora o la zona del negocio', function () {
    $this->onlyPoints([$this->point('uno')]);
    morningAt($this);
    morningAt($this);
    morningPrefs($this, ['hour' => 9]);
    morningChats($this, '2026-11-17', 5, 5);
    morningAt($this, '2026-11-18 09:09');
    expect(morningMails($this))->toHaveCount(1);

    // El negocio pasa a una zona donde ya es mañana: dentro de las mismas 12 horas tampoco sale otro.
    $this->ws->forceFill(['timezone' => 'Pacific/Auckland'])->save();
    $this->travelTo(CarbonImmutable::parse('2026-11-19 09:09', 'Pacific/Auckland'));  // 15:09 del 18 en Colombia
    $this->artisan('igr:home:daily-summary')->assertSuccessful();
    expect(morningMails($this))->toHaveCount(1);
});

it('dos trabajadores a la vez mandan uno solo', function () {
    $second = null;
    $this->onlyPoints(function () use (&$second): array {
        // Mientras uno arma el resumen, otro llega al mismo negocio.
        if ($second === null) {
            $second = -1;
            $second = app(DailySummary::class)->handle($this->ws);
        }

        return [$this->point('uno')];
    });

    expect(app(DailySummary::class)->handle($this->ws))->toBe(1)->and($second)->toBe(0)->and(morningMails($this))->toHaveCount(1);
});

it('cada negocio manda el suyo, con lo suyo', function () {
    $other = $this->workspaceFor($this->owner, 'Pinturas Demo');
    $this->onlyPoints(fn ($ws) => [$this->point('uno', title: 'Punto de '.$ws->name)]);
    morningAt($this);

    $subjects = array_map(fn (MorningNoticeMail $m) => $m->envelope()->subject, morningMails($this));
    expect($subjects)->toEqualCanonicalizing(['Punto de Clínica Sonrisa · Clínica Sonrisa', 'Punto de Pinturas Demo · Pinturas Demo'])
        ->and(DB::table('home_brief_notices')->where('user_id', $this->owner->id)->pluck('workspace_id')->all())->toEqualCanonicalizing([$this->ws->id, $other->id]);
});

it('llega a la hora que eligió cada quien, y nunca después del mediodía', function () {
    $this->onlyPoints([$this->point('uno')]);
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    morningPrefs($this, ['hour' => 9]);
    morningPrefs($this, ['hour' => 6], $admin);

    morningAt($this, '2026-11-19 05:09');
    expect(morningMails($this, $admin))->toBe([]);
    morningAt($this, '2026-11-19 06:09');
    expect(morningMails($this, $admin))->toHaveCount(1)->and(morningMails($this))->toBe([]);
    morningAt($this, '2026-11-19 09:09');
    expect(morningMails($this))->toHaveCount(1);

    // El servidor estuvo apagado toda la mañana: ya no son «buenos días».
    DB::table('home_brief_states')->delete();
    morningAt($this, '2026-11-20 12:09');
    expect(morningMails($this))->toHaveCount(1);
});

it('lo que se decide a su hora vale para ese día: lo que pase después espera a mañana', function () {
    $points = [];
    $this->onlyPoints(function () use (&$points): array {
        return $points;
    });
    morningAt($this);
    $points = [$this->point('uno')];
    morningAt($this, '2026-11-18 08:09');
    expect(morningMails($this))->toBe([]);
    morningAt($this, '2026-11-19 07:09');
    expect(morningMails($this))->toHaveCount(1);
});

it('si no pudo salir, lo intenta a la hora siguiente y el punto sigue siendo nuevo', function () {
    config(['mail.from.address' => 'hello@example.com']);                             // sin el correo de la plataforma sale por el del negocio
    $this->onlyPoints([$this->point('uno', title: '3 cobros sin pagar', magnitude: 3)]);
    $this->dispatcher->respondWith(fn () => DispatchResult::denied('no_account'));
    morningAt($this);
    expect($this->dispatcher->dispatched)->toBe([])->and(DB::table('home_brief_states')->whereNotNull('noticed_at')->count())->toBe(0);

    $this->dispatcher->respondWith(null);
    morningAt($this, '2026-11-18 08:09');
    morningAt($this, '2026-11-18 09:09');
    expect($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->to)->toBe($this->owner->email)
        ->and($this->dispatcher->dispatched[0]->context['aviso'])->toMatchArray(['titulo' => '3 cobros sin pagar', 'resumen' => 'Buenos días, Lucía.', 'detalle' => 'Para hoy: 3 cobros sin pagar.',
            'url' => $this->panel.'?punto=uno']);
});

it('por WhatsApp va en una línea y abre el primer punto; si salió por ahí, no manda además un correo', function () {
    $this->channel('whatsapp');
    $this->waTemplate('team_alert', 'APPROVED', 'utility');
    $this->onlyPoints([$this->point('uno', 'money', BriefPoint::LOSING, title: '9 posibles clientes por atender hoy'), $this->point('dos', 'agent', title: 'Tu agente tiene 2 preguntas para ti'), $this->point('tres', 'agent')]);
    morningChats($this, '2026-11-17', 1, 1);
    morningPrefs($this, ['whatsapp' => true], phone: '+573001234567');
    morningAt($this);

    $sent = $this->dispatcher->dispatched;
    expect($sent)->toHaveCount(1)->and($sent[0]->to)->toBe('+573001234567')
        ->and($sent[0]->context['aviso']['url'])->toBe($this->panel.'?punto=uno')
        ->and($sent[0]->context['aviso']['texto'])->toBe('Buenos días, Lucía. Ayer la IA atendió 1 chat y lo resolvió sola. Para hoy: 1) 9 posibles clientes por atender hoy. 2) Tu agente tiene 2 preguntas para ti. Queda 1 pendiente más en tu Inicio.')
        ->and($sent[0]->context['aviso']['texto'])->not->toContain("\n")
        ->and(morningMails($this))->toBe([]);
});

it('al celular va solo si la persona lo prendió, y además de lo demás', function () {
    $this->onlyPoints([$this->point('uno', 'money', BriefPoint::LOSING, title: '9 posibles clientes por atender hoy'), $this->point('dos', 'agent', title: 'Tu agente tiene 2 preguntas para ti')]);
    morningPrefs($this, ['push' => true]);
    morningAt($this);

    expect($this->push->sent)->toHaveCount(1)
        ->and($this->push->sent[0])->toMatchArray(['workspace' => $this->ws->id, 'user' => $this->owner->id, 'title' => '9 posibles clientes por atender hoy',
            'body' => 'También: Tu agente tiene 2 preguntas para ti.', 'url' => '/w/'.$this->ws->publicId().'?punto=uno'])
        ->and(morningMails($this))->toHaveCount(1);
});

it('quien lo tiene apagado no recibe nada por ningún lado, y solo les llega a dueños y administradores', function () {
    $this->onlyPoints([$this->point('uno')]);
    foreach ([WorkspaceRole::Marketing, WorkspaceRole::Agent, WorkspaceRole::Viewer] as $role) {
        $member = $this->addMember($this->ws, $role);
        $this->inWs(fn () => NoticePreference::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $member->id,
            'settings' => ['daily_summary' => ['email' => true, 'push' => true, 'whatsapp' => true]]]));
    }
    morningPrefs($this, ['email' => false]);
    morningAt($this);

    Mail::assertNothingSent();
    expect($this->push->sent)->toBe([])->and($this->dispatcher->dispatched)->toBe([]);
});

it('«Solo días hábiles»: calla el fin de semana y los festivos, y el primer día hábil cuenta todo ese tramo', function () {
    $this->onlyPoints([]);
    morningPrefs($this, ['business_days' => true]);
    morningChats($this, '2026-11-13', 4, 4);                                          // viernes; el lunes 16 fue festivo en Colombia
    morningChats($this, '2026-11-14', 3, 2);
    morningChats($this, '2026-11-16', 2, 1);
    foreach (['2026-11-14', '2026-11-15', '2026-11-16'] as $rest) {
        morningAt($this, $rest.' 07:09');
    }
    expect(morningMails($this))->toBe([]);

    morningAt($this, '2026-11-17 07:09');
    $mail = morningMails($this)[0];
    $mail->assertHasSubject('Así fue desde el viernes · Clínica Sonrisa');
    $mail->assertSeeInText('Desde el viernes la IA atendió 9 chats y resolvió sola 7.');

    morningChats($this, '2026-11-17', 2, 2);
    morningAt($this, '2026-11-18 07:09');
    morningMails($this)[1]->assertSeeInText('Ayer la IA atendió 2 chats y los resolvió sola.');
});

it('un chat que espera se avisa una vez; si alguien más empieza a esperar, otra', function () {
    $this->onlyPoints([]);
    $chat = morningWaiting($this, '2026-11-17 18:00');
    morningAt($this);
    morningMails($this)[0]->assertHasSubject('1 chat espera a una persona · Clínica Sonrisa');
    morningMails($this)[0]->assertSeeInHtml($this->panel.'/bandeja');

    // Sigue esperando el mismo, aunque ayer volvió a escribir y la IA le contestó (0.88.0): espera a la persona desde el martes.
    $again = CarbonImmutable::parse('2026-11-18 16:00', 'America/Bogota')->utc();
    DB::table('conversations')->where('id', $chat)->update(['person_since' => CarbonImmutable::parse('2026-11-17 18:00', 'America/Bogota')->utc(), 'awaiting_since' => null, 'last_inbound_at' => $again]);
    morningAt($this, '2026-11-19 07:09');
    expect(morningMails($this))->toHaveCount(1);

    morningWaiting($this, '2026-11-19 20:00');
    morningAt($this, '2026-11-20 07:09');
    expect(morningMails($this))->toHaveCount(2);
    morningMails($this)[1]->assertHasSubject('2 chats esperan a una persona · Clínica Sonrisa');
});

it('lo que grita arriba del Inicio va primero en el aviso, y tampoco se repite cada día', function () {
    $this->channel('whatsapp', 'error');
    $this->onlyPoints([$this->point('uno', title: '3 cobros sin pagar')]);
    morningAt($this);
    $mail = morningMails($this)[0];
    $mail->assertHasSubject('Tu WhatsApp está desconectado y 1 cosa más · Clínica Sonrisa');
    $mail->assertSeeInOrderInHtml(['Tu WhatsApp está desconectado', $this->panel.'/canales', '3 cobros sin pagar']);

    morningAt($this, '2026-11-19 07:09');
    expect(morningMails($this))->toHaveCount(1);
    // Con movimiento sale el resumen, y lo dice: sigue siendo lo primero por arreglar.
    morningChats($this, '2026-11-19', 1, 0);
    morningAt($this, '2026-11-20 07:09');
    morningMails($this)[1]->assertSeeInText('Tu WhatsApp está desconectado');
});

it('lo que se arregló y vuelve a pasar es nuevo', function () {
    $points = [$this->point('import_failed', 'setup', BriefPoint::LOSING)];
    $this->onlyPoints(function () use (&$points): array {
        return $points;
    });
    morningAt($this);
    $kept = $points;
    $points = [];
    morningAt($this, '2026-11-19 07:09');
    $points = $kept;
    morningAt($this, '2026-11-20 07:09');
    expect(morningMails($this))->toHaveCount(2);
});

it('lo que solo va en el aviso también sale ahí, sin pasar de tres', function () {
    $this->onlyPoints([
        $this->point('connect_channel', 'setup', BriefPoint::LOSING, noticeOnly: true, to: 'canales', title: 'Conecta WhatsApp o tu correo'),
        $this->point('a', 'money', BriefPoint::LOSING), $this->point('b', 'agent'), $this->point('c', 'insights', BriefPoint::IMPROVE),
    ]);
    morningAt($this);
    $mail = morningMails($this)[0];
    $mail->assertHasSubject('Conecta WhatsApp o tu correo y 2 cosas más · Clínica Sonrisa');
    $mail->assertSeeInHtml('Queda 1 pendiente más en tu Inicio');

    morningAt($this, '2026-11-19 07:09');                                             // el que no cupo sale al otro día
    morningMails($this)[1]->assertHasSubject('Punto c · Clínica Sonrisa');
});

it('lo que el Inicio ya grita arriba se dice una sola vez, aunque una fuente lo cuente a su manera', function () {
    $this->channel('whatsapp', 'error');
    $this->onlyPoints([
        $this->point('flow_stopped:whatsapp', 'flows', BriefPoint::LOSING, noticeOnly: true, to: 'conexiones', title: '2 automatizaciones no están enviando'),
        $this->point('flow_stopped:site', 'flows', BriefPoint::LOSING, noticeOnly: true, to: 'sitios/st_1', title: 'La de carritos no está enviando'),
        $this->point('cobros', 'money', BriefPoint::LOSING, to: 'conexiones?tarjeta=pagos', title: '3 cobros sin pagar'),
    ]);
    morningAt($this);
    $mail = morningMails($this)[0];
    $mail->assertHasSubject('Tu WhatsApp está desconectado y 2 cosas más · Clínica Sonrisa');
    $mail->assertSeeInOrderInText(['Tu WhatsApp está desconectado', '3 cobros sin pagar', 'La de carritos no está enviando']);
    $mail->assertDontSeeInText('2 automatizaciones no están enviando');
});

it('en el aviso también va primero lo que pierde dinero, aunque en el Inicio lo demás ya se vea en otra parte', function () {
    $this->onlyPoints([
        $this->point('connect_site', 'setup', noticeOnly: true, to: 'configurar?paso=connect', title: 'Conecta tu web'),
        $this->point('cobros', 'money', BriefPoint::LOSING, title: '3 cobros sin pagar'),
    ]);
    morningAt($this);
    morningMails($this)[0]->assertSeeInOrderInText(['3 cobros sin pagar', 'Conecta tu web']);
});

it('a quien lleva un mes sin entrar no se le repite lo mismo cada semana', function () {
    $this->onlyPoints([$this->point('uno')]);
    $this->owner->forceFill(['created_at' => now()->subYear(), 'last_login_at' => now()->subDays(40)])->save();
    morningAt($this);
    morningAt($this, '2026-11-26 07:09');
    expect(morningMails($this))->toHaveCount(1);

    // Volvió a entrar: otra vez se le recuerda.
    DB::table('user_sessions')->insert(['id' => strtoupper((string) Str::ulid()), 'user_id' => $this->owner->id, 'created_at' => now(), 'last_seen_at' => now()]);
    morningAt($this, '2026-11-27 07:09');
    expect(morningMails($this))->toHaveCount(2);
});

it('lo que preguntó un cliente no puede poner un enlace ni formato en el correo', function () {
    $this->onlyPoints([$this->point('agent_questions', title: '# Pregunta [gana aquí](https://malo.example) https://malo.example/x <b>ya</b> por la *promo 2*1* del kit_3')]);
    morningAt($this);

    $mail = morningMails($this)[0];
    $html = $mail->render();
    expect($html)->not->toContain('malo.example')->not->toContain('<b>')->not->toContain('<em>')->toContain('Pregunta gana aquí ya por la ∗promo 2∗1∗ del kit_3')
        ->and($mail->envelope()->subject)->not->toContain('malo.example');
});

it('en «Mis avisos» se elige la hora y si es solo en días hábiles', function () {
    $prefs = "/api/w/{$this->ws->publicId()}/notices/preferences";
    $this->actingAs($this->owner)->getJson($prefs)->assertOk()
        ->assertJsonPath('channels.daily_summary', ['email', 'push', 'whatsapp'])
        ->assertJsonPath('settings.daily_summary', ['email' => true, 'push' => false, 'whatsapp' => false, 'hour' => 7, 'business_days' => false]);

    $this->putJson($prefs, ['settings' => ['daily_summary' => ['hour' => 10, 'business_days' => true]]])->assertOk()
        ->assertJsonPath('settings.daily_summary', ['email' => true, 'push' => false, 'whatsapp' => false, 'hour' => 10, 'business_days' => true]);
    // Guardar otra cosa no lo cambia, y una hora que no es de la mañana no se acepta.
    $this->putJson($prefs, ['settings' => ['daily_summary' => ['push' => true]]])->assertOk()->assertJsonPath('settings.daily_summary.hour', 10);
    $this->putJson($prefs, ['settings' => ['daily_summary' => ['hour' => 15]]])->assertUnprocessable()->assertJsonValidationErrors('settings.daily_summary.hour');
});

it('al actualizar, el aviso al celular solo se prende a quien ya tenía el resumen y los avisos del celular', function () {
    $people = [];
    $add = function (string $who, WorkspaceRole $role, ?array $settings, bool $phone) use (&$people): void {
        $user = $this->addMember($this->ws, $role);
        $people[$who] = $user->id;
        if ($settings !== null) {
            DB::table('notice_preferences')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'user_id' => $user->id, 'settings' => json_encode($settings), 'created_at' => now(), 'updated_at' => now()]);
        }
        if ($phone) {
            DB::table('push_subscriptions')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'user_id' => $user->id, 'endpoint' => 'x', 'endpoint_hash' => hash('sha256', $who),
                'keys' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        }
    };
    $add('de_fabrica', WorkspaceRole::Admin, null, true);
    $add('por_whatsapp', WorkspaceRole::Admin, ['daily_summary' => ['email' => false, 'whatsapp' => true], 'leads' => ['push' => true]], true);
    $add('apagado', WorkspaceRole::Admin, ['daily_summary' => ['email' => false, 'whatsapp' => false]], true);
    $add('sin_celular', WorkspaceRole::Admin, null, false);
    $add('celular_callado', WorkspaceRole::Admin, ['appointments' => ['push' => false], 'conversations' => ['push' => false], 'leads' => ['push' => false]], true);
    $add('marketing', WorkspaceRole::Marketing, null, true);

    $migration = require database_path('migrations/2027_11_20_890102_turn_on_daily_summary_push.php');
    $migration->up();
    $migration->up();                                                                 // correrla dos veces no cambia nada

    $on = fn (string $who): bool => (json_decode((string) DB::table('notice_preferences')->where('workspace_id', $this->ws->id)->where('user_id', $people[$who])->value('settings'), true)['daily_summary']['push'] ?? false) === true;
    expect($on('de_fabrica'))->toBeTrue()->and($on('por_whatsapp'))->toBeTrue()
        ->and($on('apagado'))->toBeFalse()->and($on('sin_celular'))->toBeFalse()->and($on('celular_callado'))->toBeFalse()->and($on('marketing'))->toBeFalse()
        // Lo demás que tenía guardado queda igual.
        ->and(json_decode((string) DB::table('notice_preferences')->where('user_id', $people['por_whatsapp'])->value('settings'), true))
        ->toBe(['daily_summary' => ['email' => false, 'whatsapp' => true, 'push' => true], 'leads' => ['push' => true]])
        ->and(DB::table('notice_preferences')->whereIn('user_id', array_values($people))->count())->toBe(4);
});
