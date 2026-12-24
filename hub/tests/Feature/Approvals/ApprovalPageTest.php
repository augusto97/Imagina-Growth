<?php

use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Approvals\ApprovalFixtures;

/*
 * La página del enlace (0.94.0, docs/diseno/para-la-agencia.md §3): alguien la abre en su celular, sin cuenta, ve lo que va a salir y responde.
 * Abrirla no aprueba nada, y de lo que ya no espera respuesta dice en palabras qué pasó y qué hacer.
 */

uses(ApprovalFixtures::class);

/** El navegador de un celular: los programas que abren enlaces no se presentan así. */
const APQ_PHONE = 'Mozilla/5.0 (Linux; Android 14; SM-A155M) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Mobile Safari/537.36';

beforeEach(function () {
    $this->approvalWorld();
    $this->withHeader('User-Agent', APQ_PHONE);
});

/** La página de un pedido, con los espacios duros cambiados por espacios. */
function apqOpen(object $test, ApprovalRequest $request, string $more = ''): TestResponse
{
    app('auth')->forgetGuards();

    return $test->get($test->apqLink($request).$more);
}

/** Toca un botón de la página con lo que esa página traía. */
function apqTap(object $test, ApprovalRequest $request, string $do, array $data = []): TestResponse
{
    app('auth')->forgetGuards();

    return $test->post($test->apqLink($request), $data + ['do' => $do, 'seen' => $request->items->mapWithKeys(fn (ApprovalItem $i) => [$i->publicId() => $i->fingerprint])->all()]);
}

function apqText(TestResponse $page): string
{
    return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', html_entity_decode(strip_tags((string) preg_replace('/<(style|script)\b.*?<\/\1>/s', '', (string) $page->getContent()))))));
}

it('muestra el mensaje, a cuántas personas, cuándo y cuánto cuesta, sin mostrar a nadie de la lista', function () {
    $campaign = $this->apqCampaign('Rebajas internas', channel: 'whatsapp');
    $request = $this->apqAsk([$campaign], ['name' => 'Laura Gómez', 'channel' => 'whatsapp', 'contact' => '300 123 4567']);
    $page = apqOpen($this, $request)->assertOk();
    $text = apqText($page);

    expect($text)->toContain('¿Apruebas esta campaña?')->toContain('Camila Rojas la preparó para Café La Montaña.')->toContain('Responde antes del jueves 26 de noviembre a las 10:00 a. m.: sin tu aprobación no sale.')
        ->toContain('Rebajas de enero')->toContain('Hola Laura, tenemos rebajas')->toContain('Responde BAJA para no recibir más')->toContain('Ver la tienda')->toContain('El botón «Ver la tienda» lleva a ejemplo.com/tienda')
        ->toContain('Así llega por WhatsApp, con los datos de una persona de ejemplo')
        ->toContain('Unas 2 personas')->toContain('Grupo «Clientes de Rebajas internas»')->toContain('Jueves 26 de noviembre a las 10:00 a. m. (hora de Bogotá)')
        ->toContain('Al aprobarla, sale sola en esa fecha.')->toContain('Respondes como Laura Gómez.')
        // Ni una persona de la lista, ni el contacto de quien aprueba.
        ->not->toContain('Ana')->not->toContain('Luis')->not->toContain('300')->not->toContain('@ejemplo.com');
    expect($page->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')->and($page->headers->get('Cache-Control'))->toContain('no-store')->and($page->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($page->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'")->toContain("form-action 'self'")
        ->and($page->headers->getCookies())->toBe([]);
    // El título y lo que muestra WhatsApp al pegar el enlace no dicen nada de la campaña.
    expect((string) $page->getContent())->toContain('<title>Aprobar una campaña · Café La Montaña</title>')->toContain('<meta name="robots" content="noindex')
        ->and($this->apqState($campaign)->status)->toBe(ApprovalItem::WAITING)->and($campaign->refresh()->status)->toBe(Campaign::DRAFT);
});

it('aprobar es tocar el botón: queda quién, cuándo y desde dónde, y la campaña se programa sola', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $id = $request->items[0]->publicId();
    foreach ([1, 2] as $again) { // Dos toques dan lo mismo.
        apqTap($this, $request, 'approve:'.$id)->assertStatus(303)->assertRedirect($this->apqLink($request).'?hecho=si');
    }
    $item = $this->apqState($campaign);
    expect($item->status)->toBe(ApprovalItem::APPROVED)->and($item->answered_name)->toBe('Laura Gómez')->and($item->answered_by)->toBeNull()
        ->and($item->answered_from)->toContain('Celular')->toContain('Android')->toContain('127.0.x.x')->not->toContain('127.0.0.1')
        ->and($campaign->refresh()->status)->toBe(Campaign::SCHEDULED)
        ->and(DB::table('audit_logs')->where('action', 'campaign.approval_approved')->count())->toBe(1);

    $text = apqText(apqOpen($this, $request, '?hecho=si')->assertOk());
    expect($text)->toContain('Listo, quedó aprobada.')->toContain('La aprobaste')->toContain('Fue el lunes 23 de noviembre a las 10:00 a. m.')->not->toContain('a. m..')
        ->toContain('Sale el jueves 26 de noviembre a las 10:00 a. m.')->toContain('Ver lo que aprobaste')->toContain('Así llega por correo')
        ->not->toContain('Pedir un cambio')->not->toContain('¿Apruebas');
    // Después, sin el «Listo».
    expect(apqText(apqOpen($this, $request)))->not->toContain('Listo, quedó aprobada.')->toContain('La aprobaste');
});

it('si responde otra persona, queda su nombre; uno muy largo no pasa y no se pierde nada', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $do = 'approve:'.$request->items[0]->publicId();
    $page = apqTap($this, $request, $do, ['name' => str_repeat('Ana María ', 12)])->assertStatus(422);
    expect(apqText($page))->toContain('Ese nombre es muy largo.')->and((string) $page->getContent())->toContain('Ana María Ana María')->toContain('aria-invalid="true"')
        ->and($this->apqState($campaign)->status)->toBe(ApprovalItem::WAITING);

    apqTap($this, $request, $do, ['name' => '  Andrés   Gómez ', 'as' => 'Laura Gómez'])->assertStatus(303);
    expect($this->apqState($campaign)->answered_name)->toBe('Andrés Gómez')->and(apqText(apqOpen($this, $request)))->toContain('La aprobó Andrés Gómez');
});

it('quien dijo su nombre en la primera no lo repite en las demás, y vale el nombre que veía en la pantalla', function () {
    [$one, $two, $three] = [$this->apqCampaign('Enero 1'), $this->apqCampaign('Enero 2'), $this->apqCampaign('Enero 3')];
    $request = $this->apqAsk([$one, $two, $three]);
    $ids = $request->items->map(fn (ApprovalItem $i) => $i->publicId())->all();
    apqTap($this, $request, 'approve:'.$ids[0], ['name' => 'Andrés Gómez', 'as' => 'Laura Gómez']);
    $page = apqOpen($this, $request);
    expect(apqText($page))->toContain('Respondes como Andrés Gómez.')->and((string) $page->getContent())->toContain('name="as" value="Andrés Gómez"');
    apqTap($this, $request, 'approve:'.$ids[1], ['name' => '', 'as' => 'Andrés Gómez']);
    // Laura la tenía abierta desde antes.
    apqTap($this, $request, 'approve:'.$ids[2], ['name' => '', 'as' => 'Laura Gómez']);
    expect(array_map(fn (Campaign $c) => $this->apqState($c)->answered_name, [$one, $two, $three]))->toBe(['Andrés Gómez', 'Andrés Gómez', 'Laura Gómez']);
});

it('quien la pidió la abre con su panel abierto y solo la ve: no responde por nadie, ni con el botón de otra página', function () {
    $campaign = $this->apqCampaign(channel: 'whatsapp');
    $request = $this->apqAsk([$campaign], ['name' => 'Laura Gómez', 'channel' => 'whatsapp', 'contact' => '300 123 4567']);
    $id = $request->items[0]->publicId();
    $this->apqPanel($this->owner);
    $page = apqOpen($this, $request)->assertOk();
    expect(apqText($page))->toContain('Así lo ve Laura Gómez. Aquí solo puedes mirar, porque en este navegador está abierta la cuenta de Camila Rojas. Laura responde desde su celular o su computador.')
        ->toContain('¿Apruebas esta campaña?')->toContain('Rebajas de enero')->toContain('Unas 2 personas')->toContain('Al aprobarla, sale sola en esa fecha.')
        ->not->toContain('Pedir un cambio')->not->toContain('Respondes como')
        ->and((string) $page->getContent())->not->toContain('<form')->not->toContain('type="submit"')->not->toContain('<textarea');

    foreach (['approve:'.$id, 'approve_all', 'change:'.$id] as $do) {
        apqTap($this, $request, $do, ['name' => 'Laura Gómez', 'comment' => [$id => 'Otro precio']])->assertStatus(303)->assertRedirect($this->apqLink($request));
    }
    expect($this->apqState($campaign)->status)->toBe(ApprovalItem::WAITING)->and($campaign->refresh()->status)->toBe(Campaign::DRAFT)
        ->and(DB::table('audit_logs')->whereIn('action', ['campaign.approval_approved', 'campaign.approval_changes'])->count())->toBe(0);

    // Laura, desde su celular, responde como siempre.
    $this->apqPanel(null);
    expect(apqText(apqOpen($this, $request)))->toContain('Respondes como Laura Gómez.')->not->toContain('Así lo ve');
    apqTap($this, $request, 'approve:'.$id)->assertRedirect($this->apqLink($request).'?hecho=si');
    expect($this->apqState($campaign)->status)->toBe(ApprovalItem::APPROVED)->and($this->apqState($campaign)->answered_by)->toBeNull();
    // Después, quien la pidió ve lo que ve ella, y queda claro que no es quien la aprobó.
    $this->apqPanel($this->owner);
    expect(apqText(apqOpen($this, $request)))->toContain('Así lo ve Laura Gómez.')->toContain('La aprobaste')->not->toContain('Aquí solo puedes mirar');
});

it('con varias campañas, quien las pidió tampoco las puede aprobar de una vez', function () {
    $request = $this->apqAsk([$this->apqCampaign('Uno'), $this->apqCampaign('Dos')]);
    $this->apqPanel($this->owner);
    $page = apqOpen($this, $request)->assertOk();
    expect(apqText($page))->toContain('¿Apruebas estas 2 campañas?')->not->toContain('Aprobar las')->and((string) $page->getContent())->not->toContain('<form');
});

it('a quien se le pidió sí responde con su panel abierto, y queda con su cuenta aunque se la pidieran como a alguien sin cuenta', function () {
    $laura = $this->apqMember('Laura Gómez', WorkspaceRole::Owner);
    foreach ([['user' => $laura->publicId()], ['name' => 'Doña Laura', 'channel' => 'email', 'contact' => $laura->email], ['name' => 'laura gomez', 'channel' => 'whatsapp', 'contact' => '300 123 4567']] as $n => $to) {
        $campaign = $this->apqCampaign('Campaña '.$n);
        $request = $this->apqAsk([$campaign], $to);
        $this->apqPanel($laura);
        expect(apqText(apqOpen($this, $request)))->toContain('Respondes como '.($to['name'] ?? 'Laura Gómez').'.')->not->toContain('Así lo ve');
        apqTap($this, $request, 'approve:'.$request->items[0]->publicId())->assertRedirect($this->apqLink($request).'?hecho=si');
        $item = $this->apqState($campaign);
        expect($item->status)->toBe(ApprovalItem::APPROVED)->and($item->answered_by)->toBe($laura->id)->and($item->answered_name)->toBe($to['name'] ?? 'Laura Gómez')
            ->and(apqText(apqOpen($this, $request)))->toContain('La aprobaste')
            ->and(DB::table('audit_logs')->where('action', 'campaign.approval_approved')->where('user_id', $laura->id)->count())->toBe($n + 1);
    }
    // Si alguien más usa ese navegador y escribe su nombre, no queda como si fuera ella.
    $campaign = $this->apqCampaign('Otra');
    $request = $this->apqAsk([$campaign], ['user' => $laura->publicId()]);
    apqTap($this, $request, 'approve:'.$request->items[0]->publicId(), ['name' => 'Andrés Gómez']);
    expect($this->apqState($campaign)->answered_name)->toBe('Andrés Gómez')->and($this->apqState($campaign)->answered_by)->toBeNull();
});

it('con la regla prendida, otra persona que aprueba responde con su nombre; las demás del equipo solo la ven', function () {
    [$pedro, $ana] = [$this->apqMember('Pedro Páez'), $this->apqMember('Ana Ruiz', WorkspaceRole::Marketing)];
    $this->apqRule(users: [$pedro], guest: ['name' => 'Laura Gómez', 'channel' => 'email', 'contact' => 'laura@ejemplo.com']);
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $do = 'approve:'.$request->items[0]->publicId();
    $this->apqPanel($ana);
    expect(apqText(apqOpen($this, $request)))->toContain('está abierta la cuenta de Ana Ruiz');
    apqTap($this, $request, $do);
    expect($this->apqState($campaign)->status)->toBe(ApprovalItem::WAITING);

    $this->apqPanel($pedro);
    expect(apqText(apqOpen($this, $request)))->toContain('Respondes como Pedro Páez.');
    apqTap($this, $request, $do, ['as' => 'Laura Gómez'])->assertRedirect($this->apqLink($request).'?hecho=si');
    expect($this->apqState($campaign)->answered_name)->toBe('Pedro Páez')->and($this->apqState($campaign)->answered_by)->toBe($pedro->id);
});

it('quien tiene cuenta en otro negocio responde como cualquiera con el enlace', function () {
    $other = $this->userWith2fa();
    $this->workspaceFor($other);
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $this->apqPanel($other);
    expect(apqText(apqOpen($this, $request)))->toContain('Respondes como Laura Gómez.')->not->toContain('Así lo ve');
    apqTap($this, $request, 'approve:'.$request->items[0]->publicId())->assertRedirect($this->apqLink($request).'?hecho=si');
    expect($this->apqState($campaign)->answered_name)->toBe('Laura Gómez')->and($this->apqState($campaign)->answered_by)->toBeNull();
});

it('pedir un cambio exige decir cuál, y quien la abre después ve lo que se pidió', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $id = $request->items[0]->publicId();
    foreach (['' => 'Escribe qué quieres cambiar.', ' a ' => 'Escribe qué quieres cambiar.', str_repeat('muy largo ', 120) => 'Es muy largo. Cuéntalo en menos palabras.'] as $comment => $error) {
        $page = apqTap($this, $request, 'change:'.$id, ['comment' => [$id => $comment]])->assertStatus(422);
        expect(apqText($page))->toContain($error)->and((string) $page->getContent())->toMatch('/<details class="ask"\s+open/');
    }
    expect($this->apqState($campaign)->status)->toBe(ApprovalItem::WAITING);

    apqTap($this, $request, 'change:'.$id, ['comment' => [$id => '20% y no 15%. <b>Gracias</b>']])->assertStatus(303)->assertRedirect($this->apqLink($request).'?hecho=cambio');
    $page = apqOpen($this, $request, '?hecho=cambio')->assertOk();
    expect(apqText($page))->toContain('Listo, le mandamos tu cambio.')->toContain('Pediste un cambio')->toContain('«20% y no 15%. <b>Gracias</b>»')->toContain('Cuando lo haga, te manda la campaña otra vez.')
        ->and((string) $page->getContent())->not->toContain('<b>Gracias</b>')
        ->and($campaign->refresh()->status)->toBe(Campaign::DRAFT);
    // Ya pidió un cambio: con el mismo enlace no la aprueba.
    apqTap($this, $request, 'approve:'.$id)->assertRedirect($this->apqLink($request).'?hecho=si');
    expect($this->apqState($campaign)->status)->toBe(ApprovalItem::CHANGES)->and(apqText(apqOpen($this, $request, '?hecho=si')))->not->toContain('Listo');
});

it('si la cambian después de verla no se aprueba, y el enlace de antes lleva al nuevo, que dice qué cambió', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $item = $request->items[0];
    $template = 'tpl_'.DB::table('templates')->where('campaign_id', $campaign->id)->value('id');
    $this->actingAs($this->owner)->patchJson($this->apqApi('templates/'.$template), ['subject' => 'Otra oferta'])->assertOk();

    apqTap($this, $request, 'approve:'.$item->publicId())->assertStatus(303)->assertRedirect($this->apqLink($request));
    $text = apqText(apqOpen($this, $request));
    expect($text)->toContain('Cambió después de que te la mandaron')->toContain('Esa versión ya no va a salir.')->toContain('Camila te la tiene que mandar otra vez')->not->toContain('Hola Laura')->not->toContain('Ver la nueva')
        ->and($campaign->refresh()->status)->toBe(Campaign::DRAFT);

    $new = $this->apqAsk([$campaign]);
    expect((string) apqOpen($this, $request)->getContent())->toContain($this->apqLink($new).'"')->and(apqText(apqOpen($this, $request)))->toContain('Camila ya te mandó otra.');
    $text = apqText(apqOpen($this, $new));
    expect($text)->toContain('Esto cambió desde la última vez que la viste')->toContain('El asunto')->toContain('Antes: Oferta')->toContain('Ahora: Otra oferta');
    apqTap($this, $new, 'approve:'.$new->items[0]->publicId())->assertRedirect($this->apqLink($new).'?hecho=si');
    expect($campaign->refresh()->status)->toBe(Campaign::SCHEDULED);
});

it('un enlace que se reemplazó sin cambiar nada lleva al nuevo; si el nuevo es de otra persona, no', function () {
    $campaign = $this->apqCampaign();
    $first = $this->apqAsk([$campaign]);
    $second = $this->apqAsk([$campaign]);
    expect(apqText(apqOpen($this, $first)))->toContain('Hay una versión más nueva')->and((string) apqOpen($this, $first)->getContent())->toContain($this->apqLink($second).'"');

    $other = $this->apqAsk([$campaign], ['name' => 'Marta Díaz', 'channel' => 'email', 'contact' => 'marta@ejemplo.com']);
    $page = apqOpen($this, $second);
    expect(apqText($page))->toContain('Ya no hace falta tu respuesta')->not->toContain('Marta')->and((string) $page->getContent())->not->toContain($this->apqLink($other));
});

it('anulado, el enlace no muestra la campaña ni responde, aunque después se pida otra vez', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    $this->actingAs($this->owner)->postJson($this->apqApi('approvals/'.$request->publicId().'/cancel'))->assertOk();
    apqTap($this, $request, 'approve:'.$request->items[0]->publicId())->assertRedirect($this->apqLink($request));
    $again = $this->apqAsk([$campaign]);
    $page = apqOpen($this, $request)->assertOk();
    expect(apqText($page))->toContain('Ya no hace falta tu respuesta')->toContain('Si tienes dudas, escríbele a Camila.')->not->toContain('Oferta')->not->toContain('Hola')
        ->and((string) $page->getContent())->not->toContain($this->apqLink($again))
        ->and($campaign->refresh()->status)->toBe(Campaign::DRAFT);
    app('auth')->forgetGuards();
    $this->get($this->apqLink($request).'/correo/'.$request->items[0]->publicId().'/A')->assertNotFound();
});

it('vencido, dice que no salió y qué hacer: a la hora de salir y a los 30 días de uno sin fecha', function () {
    $dated = $this->apqAsk([$this->apqCampaign()]);
    $open = $this->apqAsk([$this->apqCampaign('Sin fecha', ['send_mode' => 'now', 'send_at' => null])]);
    expect(apqText(apqOpen($this, $open)))->toContain('Puedes responder hasta el miércoles 23 de diciembre')->toContain('Apenas la apruebes')->toContain('Al aprobarla, empieza a salir.');

    // Un minuto antes de la hora ya no alcanza, aunque el reloj no haya pasado todavía.
    $this->travelTo(CarbonImmutable::parse('2026-11-26T14:59:00Z'));
    apqTap($this, $dated, 'approve:'.$dated->items[0]->publicId())->assertRedirect($this->apqLink($dated));
    expect(apqText(apqOpen($this, $dated)))->toContain('Ya pasó la fecha y no salió')->toContain('dile a Camila que la ponga para otro día')->not->toContain('Hola Laura');
    $this->travelTo(CarbonImmutable::parse('2026-12-23T15:00:00Z'));
    expect(apqText(apqOpen($this, $open)))->toContain('Este enlace ya venció')->toContain('Dile a Camila que te la mande otra vez.');
});

it('una clave cambiada, cortada, de otro negocio o de uno cerrado no muestra nada, y lo dice en palabras', function () {
    $request = $this->apqAsk([$this->apqCampaign()]);
    $link = $this->apqLink($request);
    app('auth')->forgetGuards();
    $other = $this->workspaceFor($this->userWith2fa());
    $foreign = $this->inWs(fn () => BookingSettings::publicKey($other), $other);
    foreach ([substr($link, 0, -1).(str_ends_with($link, 'a') ? 'b' : 'a'), substr($link, 0, -10), $link.'0', preg_replace('#^/p/[^/]+#', '/p/'.$foreign, $link), '/p/pk_live_noexiste/aprobar/'.str_repeat('0', 64)] as $wrong) {
        foreach (['get', 'post'] as $verb) {
            $page = $this->{$verb}($wrong)->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            expect(apqText($page))->toContain('Este enlace no sirve')->toContain('Pídele a quien te lo mandó')->not->toContain('Oferta');
        }
    }
    DB::table('workspaces')->where('id', $this->ws->id)->update(['status' => WorkspaceClosure::STATUS]);
    expect(WorkspaceClosure::isClosed($this->ws->refresh()))->toBeTrue();
    $this->get($link)->assertNotFound();
});

it('los programas que abren el enlace para mostrarlo no ven la campaña ni cuentan como que alguien la vio', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    foreach (['WhatsApp/2.23.20.0 A', 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'TelegramBot (like TwitterBot)', 'Slackbot-LinkExpanding 1.0', 'curl/8.5.0', ''] as $agent) {
        $page = $this->withHeader('User-Agent', $agent)->get($this->apqLink($request))->assertOk();
        expect((string) $page->getContent())->toContain('Te piden una aprobación')->not->toContain('Oferta')->not->toContain('Hola')->not->toContain('Laura')->not->toContain('<form')->toContain('?ver=1');
    }
    // A una persona con un navegador raro le basta un toque.
    expect(apqText($this->get($this->apqLink($request).'?ver=1')))->toContain('¿Apruebas esta campaña?');
    expect($this->apqState($campaign)->status)->toBe(ApprovalItem::WAITING);
});

it('el correo se ve completo en su marco, y un código malo adentro no llega a correr', function () {
    $campaign = $this->apqCampaign();
    DB::table('templates')->where('campaign_id', $campaign->id)->update(['body_html' => '<html><head><style>p{color:red}</style></head><body onload="alert(1)"><p>Hola {{ contacto.nombre }}</p><script>alert(2)</script>'
        .'<a href="javascript:alert(3)">malo</a><a href="https://ejemplo.com/oferta">bueno</a><img src="https://ejemplo.com/x.jpg" onerror="alert(4)"><form action="https://malo.com"><input name="clave"></form><iframe src="https://malo.com"></iframe></body></html>']);
    $request = $this->apqAsk([$campaign]);
    $src = $this->apqLink($request).'/correo/'.$request->items[0]->publicId().'/A';
    expect((string) apqOpen($this, $request)->getContent())->toContain('src="'.$src.'"')->toContain('sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"')->not->toContain('alert(');

    $mail = $this->get($src)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    $html = (string) $mail->getContent();
    expect($html)->toContain('Hola Laura')->toContain('https://ejemplo.com/oferta')->toContain('<base target="_blank">')->toContain('color:red')->not->toContain('alert(')->not->toContain('<script')->not->toContain('<form')->not->toContain('<iframe')
        ->and($mail->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")->toContain('sandbox allow-same-origin')->not->toContain('allow-scripts')->toContain("frame-ancestors 'self'")
        ->and($mail->headers->get('Content-Type'))->toContain('text/html');
    foreach ([$src.'1', str_replace('/A', '/B', $src), str_replace($request->items[0]->publicId(), 'aqi_01MAM43G2GSWX51F7W1EYRYY45', $src)] as $wrong) {
        $this->get($wrong)->assertNotFound();
    }
});

it('las cuatro campañas de un mes, en un solo enlace: aprueba dos, pide un cambio en otra y después las que faltan', function () {
    $campaigns = array_map(fn (string $name) => $this->apqCampaign($name, contacts: [$this->contact('Ana')]), ['Uno', 'Dos', 'Tres', 'Cuatro']);
    $request = $this->apqAsk($campaigns);
    $ids = $request->items->map(fn (ApprovalItem $i) => $i->publicId())->all();
    $text = apqText(apqOpen($this, $request));
    expect($text)->toContain('¿Apruebas estas 4 campañas?')->toContain('Camila Rojas las preparó')->toContain('1 de 4 Correo · jueves 26 de noviembre')->toContain('Aprobar las 4')->and(substr_count($text, 'Falta'))->toBe(4);

    apqTap($this, $request, 'approve:'.$ids[0])->assertRedirect($this->apqLink($request).'?hecho=si');
    $page = apqOpen($this, $request, '?hecho=si');
    expect(apqText($page))->toContain('Listo, quedó aprobada. Te faltan 3.')->toContain('Aprobar las 3 que faltan')->toContain('¿Apruebas estas 3 campañas?')->and((string) $page->getContent())->toContain('href="#c2"');
    apqTap($this, $request, 'change:'.$ids[1], ['comment' => [$ids[1] => 'Otro precio']])->assertRedirect($this->apqLink($request).'?hecho=cambio');
    apqTap($this, $request, 'approve_all')->assertRedirect($this->apqLink($request).'?hecho=todas');

    expect(array_map(fn (Campaign $c) => $this->apqState($c)->status, $campaigns))->toBe(['approved', 'changes', 'approved', 'approved'])
        ->and(array_map(fn (Campaign $c) => $c->refresh()->status, $campaigns))->toBe(['scheduled', 'draft', 'scheduled', 'scheduled']);
    $text = apqText(apqOpen($this, $request, '?hecho=todas'));
    expect($text)->toContain('Listo, quedaron aprobadas.')->toContain('Ya no te falta ninguna')->toContain('Con un cambio')->not->toContain('Aprobar las');
});

it('«Aprobar las que faltan» aprueba lo que se ve en esa página: la que cambió queda por fuera y se dice', function () {
    [$one, $two] = [$this->apqCampaign('Uno'), $this->apqCampaign('Dos')];
    $request = $this->apqAsk([$one, $two]);
    DB::table('templates')->where('campaign_id', $two->id)->update(['subject' => 'Cambiado']);
    apqTap($this, $request, 'approve_all')->assertRedirect($this->apqLink($request).'?hecho=algunas');
    expect(apqText(apqOpen($this, $request, '?hecho=algunas')))->toContain('Quedaron aprobadas las que seguían igual. Mira abajo la que cambió.')
        ->and($one->refresh()->status)->toBe(Campaign::SCHEDULED)->and($two->refresh()->status)->toBe(Campaign::DRAFT);
    // Sin lo que se vio no se aprueba nada.
    $three = $this->apqCampaign('Tres');
    $request = $this->apqAsk([$three]);
    app('auth')->forgetGuards();
    foreach ([['do' => 'approve_all'], ['do' => 'approve:'.$request->items[0]->publicId()], ['do' => 'otra'], [], ['do' => ['x']], ['do' => 'approve_all', 'seen' => 'x'], ['do' => 'change:x', 'comment' => ['x' => ['y']]]] as $bad) {
        $this->post($this->apqLink($request), $bad)->assertStatus(303);
    }
    expect($three->refresh()->status)->toBe(Campaign::DRAFT);
});

it('las dos versiones de una prueba se ven las dos', function () {
    $campaign = $this->apqCampaign(channel: 'whatsapp');
    $second = $this->template('whatsapp', 'Otra');
    $first = 'tpl_'.DB::table('templates')->where('campaign_id', $campaign->id)->value('id');
    $this->actingAs($this->owner)->patchJson($this->api('/'.$campaign->publicId()), ['variants' => [['key' => 'A', 'template_id' => $first, 'weight' => 1], ['key' => 'B', 'template_id' => $second, 'weight' => 1]], 'ab_config' => ['sample_pct' => 20, 'metric' => 'clicks', 'wait_hours' => 4]])->assertOk();
    $text = apqText(apqOpen($this, $this->apqAsk([$campaign->refresh()])));
    expect($text)->toContain('Versión A')->toContain('Versión B')->toContain('Primero le llegan al 20 % de las personas.');
});

it('la fecha va en la hora del negocio, y un festivo dice cuándo sale de verdad', function () {
    // El martes 8 de diciembre es festivo en Colombia: sale el miércoles.
    $holiday = $this->apqAsk([$this->apqCampaign('Velitas', ['send_at' => '2026-12-08T15:00:00Z'])]);
    expect(apqText(apqOpen($this, $holiday)))->toContain('Miércoles 9 de diciembre a las 7:00 a. m. (hora de Bogotá)')->toContain('Se pidió para el martes 8 de diciembre a las 10:00 a. m., pero ese día es festivo');

    $this->ws->forceFill(['country' => 'MX', 'timezone' => 'America/Mexico_City'])->save();
    $mexico = $this->apqAsk([$this->apqCampaign('México')]);
    expect(apqText(apqOpen($this, $mexico)))->toContain('Jueves 26 de noviembre a las 9:00 a. m. (hora de Ciudad de México)')->toContain('Responde antes del jueves 26 de noviembre a las 9:00 a. m.');
});

it('la que espera a WhatsApp, la que se programa después y la que se detuvo lo dicen sin mostrar la falla', function () {
    $meta = $this->apqCampaign('Meta', channel: 'whatsapp');
    $this->apqMeta($meta, status: 'PENDING');
    $request = $this->apqAsk([$meta]);
    apqTap($this, $request, 'approve:'.$request->items[0]->publicId());
    expect(apqText(apqOpen($this, $request)))->toContain('WhatsApp todavía está revisando el mensaje. Sale cuando lo apruebe.');

    $notify = $this->apqAsk([$this->apqCampaign('Aviso')], onApprove: 'notify');
    expect(apqText(apqOpen($this, $notify)))->toContain('Al aprobarla, le avisamos a Camila para que la programe.');
    apqTap($this, $notify, 'approve:'.$notify->items[0]->publicId());
    expect(apqText(apqOpen($this, $notify)))->toContain('Le avisamos a Camila para que la programe.');

    $held = $this->apqCampaign('Detenida');
    $request = $this->apqAsk([$held]);
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'email')->update(['status' => 'disconnected']);
    apqTap($this, $request, 'approve:'.$request->items[0]->publicId());
    $text = apqText(apqOpen($this, $request));
    expect($text)->toContain('La aprobaste')->not->toContain('conect')->and($held->refresh()->status)->toBe(Campaign::DRAFT);
});

it('sin JavaScript también: Enter en el nombre no aprueba, y nada depende de un código', function () {
    $html = (string) apqOpen($this, $this->apqAsk([$this->apqCampaign()]))->getContent();
    preg_match_all('/<button\b[^>]*type="submit"[^>]*>/', $html, $buttons);
    expect($buttons[0][0])->toContain('disabled')->toContain('hidden')->and($html)->not->toMatch('/\son[a-z]+=/i')
        ->and(substr_count($html, '<form'))->toBe(1)->and(substr_count($html, '<h1'))->toBe(1);
    preg_match_all("/nonce-([A-Za-z0-9]+)'/", (string) apqOpen($this, $this->apqAsk([$this->apqCampaign('Otra')]))->headers->get('Content-Security-Policy'), $nonce);
    expect($nonce[1])->toHaveCount(1);
});

it('muchas veces seguidas desde la misma red, se pide esperar', function () {
    config(['igr-public.approvals.views_per_network_per_minute' => 2, 'igr-public.approvals.answers_per_network_per_minute' => 1]);
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);
    apqOpen($this, $request)->assertOk();
    apqOpen($this, $request)->assertOk();
    $page = apqOpen($this, $request)->assertStatus(429)->assertHeader('Retry-After');
    expect(apqText($page))->toContain('Espera un momento')->not->toContain('Oferta');
    // Quien ya la tenía abierta alcanza a responder.
    apqTap($this, $request, 'approve:'.$request->items[0]->publicId())->assertRedirect($this->apqLink($request).'?hecho=si');
    apqTap($this, $request, 'approve:'.$request->items[0]->publicId())->assertStatus(429);
    expect($campaign->refresh()->status)->toBe(Campaign::SCHEDULED);
});
