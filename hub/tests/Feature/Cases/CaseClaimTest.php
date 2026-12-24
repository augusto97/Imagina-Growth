<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Listeners\CaseClaimInbound;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseClaim;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Events\InboundHints;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Tasks\ChatTaskInbound;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Privacy\Actions\DeleteContactData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFormFixtures.php';

/*
 * «Recibirlo por WhatsApp» (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): la persona manda el mensaje que ya viene escrito y desde ahí su caso
 * sigue por ese chat. Que escriba ella es la prueba: nunca se le escribe primero a un número de un formulario. Ayudas con el prefijo `ccl`.
 */

uses(MessagingFixtures::class);

const CCL_ANA = '+573001234567';
const CCL_OTHER = '+573157654321';

beforeEach(function () {
    casSetup($this);
    cfoOn($this);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    Http::fake();
});

/** Llega ese WhatsApp al número del negocio. */
function cclSays($test, string $text, string $from = CCL_OTHER, bool $standby = false): Message
{
    app(InboundHandler::class)->handle($test->wa->refresh(), new InboundMessage(from: $from, providerMessageId: 'wamid.C'.Str::random(10), type: 'text', at: CarbonImmutable::now(), text: $text, standby: $standby));

    return casIn($test, fn () => Message::query()->where('direction', 'in')->orderByDesc('id')->firstOrFail());
}

/** El mensaje que deja escrito ese enlace de WhatsApp. */
function cclText(string $url): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return (string) $query['text'];
}

/** El del botón de la página de ese caso. */
function cclProof($test, SupportCase $case): string
{
    return cclText((string) casIn($test, fn () => CaseClaim::url($test->ws, $case)));
}

/** El de quien perdió su enlace. */
function cclAsk($test, int $number): string
{
    return cclText((string) casIn($test, fn () => CaseClaim::askUrl($test->ws, $number)));
}

function cclChat($test, Message $message): Conversation
{
    return casIn($test, fn () => Conversation::query()->findOrFail($message->conversation_id));
}

function cclUrl($test, SupportCase $case): string
{
    return casIn($test, fn () => CaseLink::url($test->ws, $case));
}

it('quien llenó el formulario toca el botón de su página y su caso sigue por ese chat', function () {
    cfoSend($this)->assertRedirect(); // Luz, con su correo
    $case = cfoCases($this)[0];
    $this->get(cfoPage($this, $case))->assertOk()->assertSee('https://wa.me/573000000000?text=', false)->assertSee(rawurlencode('ref: '.CaseClaim::proof($case)), false);
    $before = count($this->mailer->dispatched);

    expect(cclProof($this, $case))->toBe('Quiero recibir aquí las novedades de mi caso 1001 (ref: '.CaseClaim::proof($case).')');
    $chat = cclChat($this, cclSays($this, cclProof($this, $case)));

    // Ese número no estaba en ninguna ficha: el chat queda unido por la clave, pero lo que escribió sigue sin comprobar.
    $case = casNow($this, $case);
    expect([$case->conversation_id, $case->known, $chat->contact_id === $case->contact_id])->toBe([$chat->id, false, false]);
    $told = array_slice($this->mailer->dispatched, $before);
    expect($told)->toHaveCount(1)->and([$told[0]->contactId, $told[0]->sourceId, $told[0]->channelAccountId])->toBe([$chat->contact_id, $chat->id, $this->wa->id])
        ->and($told[0]->context['text'])->toBe('Listo, por aquí te contamos en qué va tu caso 1001. Te respondemos a más tardar el 26 de enero. Aquí lo ves completo y puedes agregar algo: '.cclUrl($this, $case));

    // La respuesta le llega ahí, no al correo.
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te enviamos otra crema.', [], true, $this->owner->id));
    $last = end($this->mailer->dispatched);
    expect($last->sourceId)->toBe($chat->id)->and($last->context['text'])->toContain('Te enviamos otra crema.')
        ->and(casLast(casNow($this, $case), 'resolved')->sent_by)->toBe('chat');
});

it('si escribe desde el teléfono que puso, además queda comprobado que es suyo', function () {
    $case = cfoCase($this);
    $moves = casMoves(fn () => cclSays($this, cclProof($this, $case), CCL_ANA));

    expect(casNow($this, $case)->known)->toBeTrue()->and($moves)->toBe(['joined']);
});

it('dice cómo va: con respuesta, anulado o demorado', function () {
    $case = cfoCase($this);
    $said = function () use ($case): string {
        cclSays($this, cclProof($this, $case), CCL_ANA);

        return (string) last(casTexts($this));
    };

    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00', 'America/Bogota'));
    expect($said())->toBe('Listo, por aquí te contamos en qué va tu caso 1001. Te íbamos a responder a más tardar el 26 de enero y todavía estamos en eso. Aquí lo ves completo y puedes agregar algo: '.cclUrl($this, $case));
    casDo($this, fn (CaseDesk $d) => $d->resolve(casNow($this, $case), 'Listo, va otra.', [], false, $this->owner->id));
    expect($said())->toBe('Tu caso 1001 ya tiene respuesta. Aquí la ves: '.cclUrl($this, $case));

    $other = cfoCase($this, ['what' => 'Otra cosa.']);
    casDo($this, fn (CaseDesk $d) => $d->cancel($other, 'Repetido.', $this->owner->id));
    cclSays($this, cclProof($this, $other), CCL_ANA);
    expect(last(casTexts($this)))->toBe('Anulamos tu caso 1002. Aquí queda el registro: '.cclUrl($this, $other));
});

it('quien perdió el enlace lo recibe solo si escribe desde el WhatsApp de esa ficha', function () {
    $case = cfoCase($this);
    expect(cclAsk($this, 1001))->toBe('Quiero el enlace de mi caso 1001 (ref: '.CaseClaim::ask(1001).')');

    // Otro teléfono, o un número que no existe: no pasa nada y el chat sigue como cualquiera.
    $sent = count($this->mailer->dispatched);
    cclSays($this, cclAsk($this, 1001));
    cclSays($this, cclAsk($this, 7777), CCL_ANA);
    expect(count($this->mailer->dispatched))->toBe($sent)->and(casNow($this, $case)->conversation_id)->toBeNull();

    cclSays($this, cclAsk($this, 1001), CCL_ANA);
    expect(last(casTexts($this)))->toContain(cclUrl($this, $case))->and(casNow($this, $case)->known)->toBeTrue();
});

it('una clave cambiada, de otro negocio o de quien pidió borrar sus datos no abre nada', function () {
    $case = cfoCase($this);
    $second = cfoCase($this, ['what' => 'Otra cosa.']);
    $sent = count($this->mailer->dispatched);
    $proof = CaseClaim::proof($case);
    $mixed = substr(CaseClaim::proof($second), 0, 6).substr($proof, 6); // el número de uno con la firma del otro
    $foreign = CaseClaim::proof((new SupportCase)->forceFill(['id' => $case->id, 'workspace_id' => 'otro', 'number' => 1001]));
    foreach ([$mixed, $foreign, substr($proof, 0, 11).($proof[11] === 'A' ? 'C' : 'A')] as $code) {
        cclSays($this, "Quiero recibir aquí las novedades de mi caso 1001 (ref: {$code})");
    }
    expect(count($this->mailer->dispatched))->toBe($sent);

    casIn($this, fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact, $this->owner->id));
    cclSays($this, cclProof($this, $case));
    expect(count($this->mailer->dispatched))->toBe($sent)->and(casNow($this, $case)->conversation_id)->toBeNull();
});

it('ni la bienvenida, ni el agente, ni una acción del chat contestan encima', function () {
    $settings = (array) $this->ws->settings;
    $settings['inbox'] = ['auto_reply' => ['welcome' => ['enabled' => true, 'text' => null], 'away' => ['enabled' => true, 'text' => null], 'reply_minutes' => 30]];
    $this->ws->forceFill(['settings' => $settings])->save();
    $case = cfoCase($this);
    $auto = fn (): int => count(array_filter($this->mailer->dispatched, fn (OutboundMessage $m) => str_starts_with((string) $m->idempotencyKey, AutoReply::KEY_PREFIX)));

    $proof = cclSays($this, cclProof($this, $case));
    expect($auto())->toBe(0)->and(casIn($this, fn () => ChatTaskInbound::mine(cclChat($this, $proof), $proof)))->toBeFalse();
    $ask = cclSays($this, cclAsk($this, 1001), CCL_ANA);
    expect($auto())->toBe(0);
    // El que no se puede contestar aquí (otro teléfono, sin la clave) se atiende como cualquier mensaje.
    $stranger = cclSays($this, cclAsk($this, 1001), '+573009998877');
    expect($auto())->toBe(1)->and(casIn($this, fn () => ChatTaskInbound::mine(cclChat($this, $stranger), $stranger)))->toBeTrue();

    casIn($this, fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $ai = FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?');
    $hears = fn (Message $m) => casIn($this, function () use ($m): void {
        $chat = Conversation::query()->findOrFail($m->conversation_id);
        $chat->forceFill(['ai_mode' => 'auto'])->save();
        app(ConversationAgent::class)->onInbound($chat, $m);
    });
    $hears($proof);
    $hears($ask);
    expect($ai->requests)->toBe([]);
    $hears($stranger);
    expect(collect($ai->requests)->pluck('request.feature')->all())->toContain('sales_agent');
});

it('si otro asistente tiene ese chat, el caso queda unido y no se le escribe', function () {
    $case = cfoCase($this);
    $sent = count($this->mailer->dispatched);
    cclSays($this, cclProof($this, $case), CCL_ANA, standby: true);

    expect(count($this->mailer->dispatched))->toBe($sent)->and(casNow($this, $case)->conversation_id)->not->toBeNull();
});

it('mandarlo muchas veces no llena el chat', function () {
    config(['igr-public.cases.claims_per_chat_per_day' => 2]);
    $case = cfoCase($this);
    $sent = count($this->mailer->dispatched);
    foreach (range(1, 4) as $_) {
        cclSays($this, cclProof($this, $case), CCL_ANA);
    }
    expect(count($this->mailer->dispatched) - $sent)->toBe(2);
});

it('con cualquier otro mensaje no se encola', function () {
    $queued = fn (string $text, ?string $button = null, Channel $channel = Channel::WhatsApp): bool => app(CaseClaimInbound::class)
        ->shouldQueue(new InboundMessageReceived($this->ws->id, 'msg', 'cnv', $this->contact->id, false, InboundHints::of($channel, $text, $button)));

    expect([$queued('Hola, ¿tienen envío a Pereira?'), $queued('Sí', 'igr_optin:y:12'), $queued(cclAsk($this, 1001), null, Channel::Instagram), $queued(cclAsk($this, 1001))])->toBe([false, false, false, true]);
});
