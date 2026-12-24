<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\CaseMessenger;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\Templates\Contracts\TemplateRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Por dónde se le escribe a la persona sobre su caso (0.91.0): por lo que hoy se pueda, una sola vez, y nunca a un teléfono que alguien
 * escribió en un formulario y no se sabe si es suyo.
 */

/** @return array{0: string, 1: list<string>} por dónde saldría y qué falta para algo mejor */
function casWay($test, SupportCase $case, ?string $userId = null): array
{
    $route = casRoute($test, $case, $userId);

    return [$route->via, $route->missing];
}

it('va por su chat abierto; con las 24 horas pasadas, por la plantilla aprobada, y sin ella, por correo', function () {
    casSetup($this);
    $chat = casChat($this);
    $case = casOpen($this, ['chat' => $chat]);
    expect(casRoute($this, $case)->via)->toBe('chat')->and(casRoute($this, $case)->chat->id)->toBe($chat->id)
        ->and(casLast($case, 'opened')->only(['sent_by']))->toBe(['sent_by' => 'chat'])->and(casLast($case, 'opened')->message_id)->not->toBeNull()
        ->and($this->mailer->dispatched[0]->kind->value)->toBe('service');

    $this->travelTo(now()->addHours(25));
    expect(casWay($this, $case))->toBe(['email', []]);
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Ya lo vimos.', [], $this->owner->id));
    $mail = end($this->mailer->dispatched);
    expect([$mail->channel->value, $mail->kind->value, $mail->context['subject']])->toBe(['email', 'transactional', 'Novedad de tu caso 1001'])
        ->and($mail->context['html'])->toContain('Ya lo vimos.')->toContain('Ver mi caso')->toContain(casIn($this, fn () => CaseLink::url($this->ws, casNow($this, $case))))
        ->and($mail->context['html'])->not->toContain('en qué va:', 'con el botón debajo no hace falta')
        ->and($mail->sourceId)->toBe($case->publicId());

    $template = casTemplate($this);
    expect(casRoute($this, $case)->template->id)->toBe($template->id);
    casDo($this, fn (CaseDesk $d) => $d->tell($case, "Dos líneas:\nla segunda.", [], $this->owner->id));
    $wa = end($this->mailer->dispatched);
    expect([$wa->channel->value, $wa->kind->value, $wa->templateId])->toBe(['whatsapp', 'utility', $template->id])
        ->and($wa->context['caso'])->toMatchArray(['numero' => '1001', 'novedad' => 'te escribimos', 'fecha' => '26 de enero'])
        ->and(casLast($case, 'told')->sent_by)->toBe('template');

    // Sin aprobar no sale por ahí.
    DB::table('wa_templates')->update(['status' => 'PENDING']);
    expect(casRoute($this, $case)->via)->toBe('email');
});

it('por un número no oficial va el texto, aunque no tenga un chat', function () {
    casSetup($this);
    casIn($this, fn () => $this->wa->forceFill(['provider' => 'imagina_whats'])->save());
    $case = casOpen($this);

    expect(casLast($case, 'opened')->sent_by)->toBe('whatsapp')->and($this->mailer->dispatched[0]->kind->value)->toBe('transactional')
        ->and(casTexts($this)[0])->toStartWith('Abrimos tu caso 1001 el 4 de enero a las 8:00 a. m.');
});

it('a un teléfono escrito en un formulario no se le escribe hasta que esa persona nos escriba', function () {
    casSetup($this);
    casTemplate($this);
    $other = casChat($this); // alguien ya escribió desde ese número
    $case = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false]);
    expect(casLast($case, 'opened')->sent_by)->toBe('email')->and($this->mailer->dispatched)->toHaveCount(1);

    // Sin correo, solo lo ve en su página, y la pantalla dice por qué.
    $luz = casPerson($this, 'Luz', '+573009998877');
    $only = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false, 'contact' => $luz]);
    expect(casLast($only, 'opened')->sent_by)->toBe('page')->and(casWay($this, $only))->toBe(['page', ['known']]);

    // Escribió desde ese mismo número: es suyo.
    $case = casDo($this, fn (CaseDesk $d) => $d->join($case, $other));
    expect($case->known)->toBeTrue()->and(casRoute($this, $case)->chat->id)->toBe($other->id);
});

it('si escribe desde otro número con la clave de su página, va por ese chat y no por los demás', function () {
    casSetup($this);
    casTemplate($this);
    casChat($this);
    $case = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false]);
    $luz = casPerson($this, 'Luz', '+573009998877');
    $chat = casChat($this, $luz);

    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->join($case, $chat))))->toBe('chat');
    $case = casDo($this, fn (CaseDesk $d) => $d->join($case, $chat, proven: true));
    expect($case->known)->toBeFalse('que abra la página no dice que el teléfono del formulario sea suyo')->and($case->contact_id)->toBe($this->contact->id)
        ->and(casRoute($this, $case)->chat->id)->toBe($chat->id);
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Hola.', [], $this->owner->id));
    expect(end($this->mailer->dispatched)->contactId)->toBe($luz->id);

    // Pasadas las 24 horas no se le escribe al teléfono que no se conoce: va al correo.
    $this->travelTo(now()->addHours(25));
    expect(casRoute($this, $case)->via)->toBe('email');
});

it('quien escribió en la web y ya se fue lo recibe por otro lado, y si no hay otro, lo encuentra al volver', function () {
    casSetup($this);
    $web = casIn($this, fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'status' => 'active', 'is_default' => true, 'external_id' => 'web-1']));
    $pablo = casPerson($this, 'Pablo', null, 'pablo@ejemplo.com');
    $chat = casChat($this, $pablo, $web);
    $case = casOpen($this, ['contact' => $pablo, 'chat' => $chat]);

    expect(casWay($this, $case))->toBe(['email', []]);
    WebChatPresence::seen($this->ws->id, $chat->id, 'https://tienda.test/', 'Inicio');
    expect(casRoute($this, $case)->via)->toBe('chat');
    $this->travelTo(now()->addMinutes(5));
    expect(casRoute($this, $case)->via)->toBe('email');
    DB::table('contacts')->where('id', $pablo->id)->update(['email' => null, 'email_bidx' => null]);
    expect(casRoute($this, $case)->via)->toBe('chat');
});

it('con el teléfono o el correo bloqueado no se insiste, y lo dice', function () {
    casSetup($this);
    casTemplate($this);
    $case = casOpen($this, ['tell' => false]);
    expect($this->mailer->dispatched)->toBe([], 'se eligió no escribirle')->and(casLast($case, 'opened')->sent_by)->toBeNull()->and(casRoute($this, $case)->via)->toBe('template');

    casIn($this, fn () => Suppression::add($this->ws->id, 'whatsapp', $this->contact->phone_bidx, 'wa_block'));
    expect(casRoute($this, $case)->via)->toBe('email');
    casIn($this, fn () => Suppression::add($this->ws->id, 'email', $this->contact->email_bidx, 'bounce'));
    expect(casWay($this, $case))->toBe(['page', ['blocked']]);
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Hola.', [], $this->owner->id));
    expect($this->mailer->dispatched)->toBe([])->and(casLast($case, 'told')->sent_by)->toBe('page', 'queda escrito en su página');
});

it('sin correo del negocio usa el de la plataforma, y si tampoco hay, lo dice', function () {
    casSetup($this);
    casIn($this, fn () => $this->wa->delete());
    casIn($this, fn () => $this->email->delete());
    $case = casOpen($this, ['tell' => false]);
    config(['mail.default' => 'log']);
    expect(casWay($this, $case))->toBe(['page', ['email_account']]);

    config(['mail.default' => 'smtp', 'mail.from.address' => 'hola@plataforma.test']);
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Hola.', [], $this->owner->id));
    expect(casLast($case, 'told')->sent_by)->toBe('email')->and(end($this->mailer->dispatched)->channelAccountId)->toBeNull();

    $nadie = casPerson($this, 'Nadie');
    expect(casWay($this, casOpen($this, ['contact' => $nadie])))->toBe(['page', ['address']]);
});

it('si un camino falla sigue con el otro, y lo que ya salió no sale otra vez', function () {
    casSetup($this);
    $this->mailer->respondWith(fn (OutboundMessage $m) => $m->channel->value === 'whatsapp' ? DispatchResult::denied('no_account') : null);
    $case = casOpen($this, ['chat' => casChat($this)]);
    expect(casLast($case, 'opened')->sent_by)->toBe('email')->and($this->mailer->dispatched)->toHaveCount(1);

    // El proceso se cayó antes de anotarlo y el reloj lo intenta otra vez, ahora con el chat funcionando.
    $this->mailer->respondWith(null);
    casIn($this, fn () => app(CaseMessenger::class)->send($this->ws, casNow($this, $case), casLast($case, 'opened')));
    expect($this->mailer->dispatched)->toHaveCount(1);
});

/** @return list<array<string, mixed>> lo que se le pidió a Meta */
function casMeta(): array
{
    return Http::recorded(fn ($request) => str_starts_with($request->url(), 'https://graph.test'))->map(fn (array $r) => $r[0]->data())->values()->all();
}

it('de verdad: al reintentar uno que ya salió no lo repite, y dice por dónde salió', function () {
    casSetup($this, real: true);
    $sent = $this->fakeSes();
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.3']]])]);
    $case = casOpen($this);
    expect(casLast($case, 'opened')->sent_by)->toBe('email');

    DB::table('support_case_events')->update(['sent_by' => 'pending', 'message_id' => null]);
    casChat($this); // hoy lo mejor sería su chat
    casIn($this, fn () => app(CaseMessenger::class)->send($this->ws, casNow($this, $case), casLast($case, 'opened')));
    expect(casLast($case, 'opened')->sent_by)->toBe('email')->and(casMeta())->toBe([])->and(collect($sent)->where('name', 'SendEmail'))->toHaveCount(1);
});

it('de verdad: el correo sale por la cuenta del negocio y el WhatsApp queda en el chat', function () {
    casSetup($this, real: true);
    $sent = $this->fakeSes();
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
    $case = casOpen($this, ['chat' => $chat = casChat($this)]);
    $text = casMeta()[0]['text']['body'];
    $message = casIn($this, fn () => Message::query()->findOrFail(casLast($case, 'opened')->message_id));
    expect($text)->toStartWith('Abrimos tu caso 1001 el 4 de enero a las 8:00 a. m. Te respondemos a más tardar el 26 de enero. Aquí ves en qué va: https://go.test/')
        ->and($message->conversation_id)->toBe($chat->id)->and($message->status)->toBe('sent');

    $this->travelTo(now()->addHours(25));
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te enviamos otro.', [], true, $this->owner->id));
    $mail = json_encode(collect($sent)->firstWhere('name', 'SendEmail'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    expect(casLast($case, 'resolved')->sent_by)->toBe('email')->and($mail)->toContain('Te enviamos otro.');
});

it('de verdad: la plantilla llega con los datos del caso', function () {
    casSetup($this, real: true);
    app()->forgetInstance(TemplateRenderer::class);
    casTemplate($this);
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.2']]])]);
    $case = casOpen($this);

    expect(casLast($case, 'opened')->sent_by)->toBe('template');
    // El enlace va corto, como en las demás plantillas, y lleva a la página del caso.
    $values = array_column(casMeta()[0]['template']['components'][0]['parameters'], 'text');
    expect(array_slice($values, 0, 3))->toBe(['1001', 'lo recibimos', '26 de enero'])->and($values[3])->toStartWith('https://go.test/');
    $this->get(str_replace('https://go.test', '', $values[3]))->assertRedirectContains(casIn($this, fn () => CaseLink::url($this->ws, casNow($this, $case))));
});
