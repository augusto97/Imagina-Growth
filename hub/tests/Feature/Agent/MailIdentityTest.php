<?php

declare(strict_types=1);

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Tools\IdentityGate;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Email\Mailbox\MailIdentity;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Support\Pii\BlindIndex;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Email;
use Tests\Feature\Messaging\Support\MailboxFixtures;

require_once __DIR__.'/../Bookings/BookingFixtures.php';

/*
 * Quién es quien escribe un correo (0.96.0, docs/diseno/correo-que-entra.md §4.3): cualquiera puede poner la dirección de otro como remitente. Sin la
 * firma de su dominio, el agente no muestra ni cambia nada de esa persona, con ninguna herramienta; con ella, es quien dice.
 */

uses(MailboxFixtures::class);

beforeEach(function () {
    $this->setUpMailbox();
    $this->travelTo('2026-12-17 15:00:00');
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'off', 'mail' => ['mode' => 'auto'], 'max_steps' => 6,
        'persona_name' => 'Sofía', 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    // Luisa ya es cliente: su pedido 1045 está en la tienda.
    $this->asked = [];
    Http::fake(['tienda.co/*' => function (HttpRequest $request) {
        $body = json_decode($request->body(), true);
        if ($body['command'] !== 'order.status') {
            return Http::response(['ok' => false], 400);
        }
        $this->asked[] = $body['args'];

        return $body['args']['number'] === '1045' && ($body['args']['email'] ?? null) === 'luisa@cliente.example'
            ? Http::response(['ok' => true, 'data' => ['status' => 'processing', 'status_label' => 'En preparación', 'total' => '282000.00', 'currency' => 'COP', 'created_at' => '2026-12-10T10:00:00Z']])
            : Http::response(['ok' => false, 'error' => ['code' => 'not_found']], 404);
    }]);
    [$this->site] = $this->connectedSite($this->ws);
    $this->luisa = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Luisa', 'country' => 'CO', 'email' => 'luisa@cliente.example',
        'email_bidx' => BlindIndex::email($this->ws->id, 'luisa@cliente.example'), 'created_at' => now()->subMonth()]));
    ($this->in)(fn () => LeadSettings::query()->create(['workspace_id' => $this->ws->id, 'ai_brief' => false]));
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->ai = FakeAiGateway::install();
});

function mailTurn($test): AgentTurn
{
    return ($test->in)(fn () => AgentTurn::query()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());
}

/** @return array<string, mixed> lo que la herramienta le devolvió a la IA */
function mailToolOut(AgentTurn $turn, int $call = 0): array
{
    return (array) json_decode((string) ($turn->tool_calls[$call]['output'] ?? ''), true);
}

it('uno sin firma no ve su pedido y uno firmado sí', function () {
    $this->ai->callTool('get_order_status', ['order_number' => '1045'])->reply("Hola, Luisa:\n\nPara eso te escribe alguien del equipo.\n\nQuedamos atentos.");
    $this->arrives($this->mail('¿Dónde va mi pedido 1045?'));
    $turn = mailTurn($this);
    expect($this->asked)->toBe([])->and(mailToolOut($turn))->toMatchArray(['needs_identity' => true])->and(json_encode($turn->tool_calls))->not->toContain('282000');
    $chat = $this->mailChats()->sole();
    expect(($this->in)(fn () => ChatIdentity::of($chat)))->toBe(ChatIdentity::ASKS)->and($chat->contact_id)->toBe($this->luisa->id);

    $this->ai->callTool('get_order_status', ['order_number' => '1045'])->reply("Hola, Luisa:\n\nTu pedido 1045 está en preparación.\n\nQuedamos atentos.");
    $this->travel(1)->hours();
    $this->arrives($this->mail('Hola, ¿dónde va mi pedido 1045?', subject: 'Mi pedido', signed: true));
    expect($this->asked)->toBe([['number' => '1045', 'email' => 'luisa@cliente.example']])->and(mailToolOut(mailTurn($this)))->toMatchArray(['status' => 'processing'])
        ->and(($this->in)(fn () => ChatIdentity::of($this->mailChats()->last())))->toBe(ChatIdentity::PROVEN);
});

it('firmado con otro dominio, o que pide responder a otra dirección, tampoco comprueba quién es', function (Closure $mail) {
    $this->ai->callTool('get_order_status', ['order_number' => '1045'])->reply("Hola:\n\nTe escribe alguien del equipo.");
    $this->arrives($mail($this));
    expect($this->asked)->toBe([])->and(mailToolOut(mailTurn($this)))->toMatchArray(['needs_identity' => true]);
})->with([
    'otro dominio firma por ella' => [fn ($t) => $t->mail('¿Dónde va mi pedido 1045?', 'Luisa <luisa@otra.example>', signed: true)],
    'la respuesta va a otra parte' => [fn ($t) => $t->mail('¿Dónde va mi pedido 1045?', also: fn (Email $m) => $m->replyTo('luisa.gomez@otra.example'), signed: true)],
]);

it('uno falso en el hilo deja sin comprobar al siguiente, aunque venga firmado', function () {
    $this->ai->reply("Hola, Luisa:\n\n¿Qué necesitas?")->callTool('get_order_status', ['order_number' => '1045'])->reply("Hola, Luisa:\n\nTe escribe alguien del equipo.");
    $this->arrives($this->mail('Cámbiame la dirección de entrega a la calle 1.'));
    $this->travel(1)->hours();
    $this->arrives($this->mail('Sí, por favor. ¿Y cómo va mi pedido 1045?', also: $this->replies('m1@cliente.example'), signed: true));
    expect($this->mailChats())->toHaveCount(1)->and($this->asked)->toBe([])->and(mailToolOut(mailTurn($this)))->toMatchArray(['needs_identity' => true])
        ->and(end($this->ai->requests)['request']->messages[0]['content'])->toContain('[Este correo no comprueba quién lo escribió]');
});

it('quien estaba en copia no recibe nada de la persona del chat, aunque su correo esté firmado', function () {
    $this->ai->reply("Hola, Luisa:\n\n¿De qué color?")->callTool('get_order_status', ['order_number' => '1045'])->reply("Hola, Pedro:\n\nEso se lo contamos a Luisa.");
    $this->arrives($this->mail('Quiero pintar la sala.', also: fn (Email $m) => $m->cc('Pedro <pedro@cliente.example>'), signed: true));
    $this->travel(1)->hours();
    $this->arrives($this->mail('Y yo quiero saber cómo va el pedido 1045 de ella.', 'Pedro <pedro@cliente.example>', also: $this->replies('m1@cliente.example'), signed: true));
    expect($this->mailChats())->toHaveCount(1)->and($this->asked)->toBe([])->and(mailToolOut(mailTurn($this)))->toMatchArray(['needs_identity' => true])
        ->and($this->lastSent()->to[0]->email)->toBe('pedro@cliente.example');
    expect(json_encode(end($this->ai->requests)['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('la conversación es con otra persona')->toContain('[Lo escribió otra persona, que estaba en copia]');
});

it('sin comprobar no ve ni cambia sus citas, y el equipo no lee lo que no es de quien escribe', function () {
    [$service] = ($this->in)(function () {
        bookingHours($this->ws);
        $service = bookingService($this->ws, ['name' => 'Asesoría de color']);
        Appointment::query()->create(['workspace_id' => $this->ws->id, 'service_id' => $service->id, 'contact_id' => $this->luisa->id, 'status' => 'confirmed', 'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(), 'manage_token' => ManageToken::generate()]);

        return [$service];
    });
    $this->ai->callTool('my_appointments', [])->reply("Hola, Luisa:\n\nTe escribe alguien del equipo.");
    $this->arrives($this->mail('¿Cuándo es mi cita? Cancélala, por favor.'));
    $out = json_encode(mailTurn($this)->tool_calls, JSON_UNESCAPED_UNICODE);
    expect($out)->not->toContain('Asesoría de color')->not->toContain($service->publicId())
        ->and(($this->in)(fn () => Appointment::query()->sole()->status))->toBe('confirmed');
});

it('no dice que la persona es cliente ni le cuenta a la IA lo que se sabe de ella si no está comprobado', function () {
    ($this->in)(function () {
        $this->luisa->forceFill(['orders_count' => 3])->save();
        Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'contact_id' => $this->luisa->id, 'external_id' => '1045', 'number' => '1045',
            'status' => 'processing', 'is_paid' => true, 'total' => '282000.00', 'currency' => 'COP', 'created_at' => now()->subDays(3)]);
    });
    $this->ai->reply("Hola, Luisa:\n\nClaro que sí.")->reply("Hola, Luisa:\n\nClaro que sí.");
    $this->arrives($this->mail('¿Tienen pintura blanca?'));
    $prompt = json_encode($this->ai->requests[0]['request'], JSON_UNESCAPED_UNICODE);
    expect($prompt)->not->toContain('3 compras')->not->toContain('Ya es cliente')->toContain('el correo no comprueba');
    $this->travel(1)->hours();
    $this->arrives($this->mail('¿Y tienen azul?', subject: 'Otra', signed: true));
    expect(json_encode($this->ai->requests[1]['request'], JSON_UNESCAPED_UNICODE))->toContain('Ya es cliente: 3 compras')->toContain('el correo comprueba que salió')->not->toContain('el correo no comprueba');
});

it('«sí» o «la 2» de un remitente falso no deciden nada', function () {
    $this->ai->reply("Hola, Luisa:\n\n¿Cuál prefieres?");
    $this->arrives($this->mail('Quiero una cita', signed: true));
    $chat = $this->mailChats()->sole();
    $offer = ($this->in)(fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'out')->firstOrFail());
    $offer->forceFill(['payload' => ['options' => [['n' => 1, 'id' => 'bk1:uno', 'title' => 'Lunes 10:30'], ['n' => 2, 'id' => 'bk1:dos', 'title' => 'Martes 9:00']]] + (array) $offer->payload])->save();
    $this->travel(5)->minutes();
    $this->arrives($this->mail('La 2', also: $this->replies('m1@cliente.example')));
    expect(((array) $this->mailMessages($chat->id)->where('direction', 'in')->last()->payload))->not->toHaveKey('button_payload');
    $this->travel(5)->minutes();
    $offer->newQuery()->withoutGlobalScopes()->whereKey($offer->id)->update(['created_at' => now()]);
    $this->arrives($this->mail('La 2', also: $this->replies('m1@cliente.example'), signed: true));
    expect($this->mailMessages($chat->id)->where('direction', 'in')->last()->payload['button_payload'] ?? null)->toBe('bk1:dos');
});

it('ninguna herramienta que da o cambia lo de alguien corre sin comprobar quién es: ni pedidos, ni citas, ni paquetes, ni cobros', function () {
    $this->ai->reply('Hola.')->reply('Hola.');
    $ran = new ArrayObject;
    $guard = function () use ($ran): array {
        $chat = $this->mailChats()->last();

        return ($this->in)(function () use ($chat, $ran): array {
            $run = new AgentRun($this->ws, AgentSettings::current($this->ws->id), $this->site, $chat, $this->luisa);
            $tools = array_map(fn (string $name): AiTool => new AiTool($name, 'x', ['type' => 'object'], function () use ($name, $ran): array {
                $ran[] = $name;

                return ['ok' => true];
            }), [...IdentityGate::PERSONAL, 'save_contact_field', 'save_qualification_answer', 'move_lead_stage', 'una_nueva_que_nadie_clasificó']);

            return array_map(fn (AiTool $t): array => ($t->handler)([]), app(IdentityGate::class)->guard($run, $tools));
        });
    };
    $this->arrives($this->mail('Hola'));
    foreach ($guard() as $out) {
        expect(($out['needs_identity'] ?? null) === true || ($out['ok'] ?? null) === false)->toBeTrue();
    }
    expect($ran->getArrayCopy())->toBe([]);
    $this->travel(1)->hours();
    $this->arrives($this->mail('Hola', subject: 'Otra cosa', signed: true));
    $guard();
    expect($ran->getArrayCopy())->toContain('una_nueva_que_nadie_clasificó', ...IdentityGate::PERSONAL);
});

it('de un correo sin comprobar no se aprende nada de la persona', function () {
    ($this->in)(fn () => LeadSettings::query()->where('workspace_id', $this->ws->id)->update(['ai_brief' => true]));
    $this->ai->reply('Hola.');
    $this->arrives($this->mail('Vivo en Cartagena y quiero comprar pintura para 40 metros.'));
    $rows = fn () => ($this->in)(fn () => MailIdentity::theirs($this->mailChats()->last(), Message::query()->where('conversation_id', $this->mailChats()->last()->id)->get())->where('direction', 'in')->count());
    expect($rows())->toBe(0)->and(array_column(array_column($this->ai->requests, 'request'), 'feature'))->not->toContain('lead_brief')
        ->and($this->luisa->refresh()->getAttribute('city'))->toBeNull();
    $this->travel(1)->hours();
    $this->arrives($this->mail('Vivo en Cartagena y quiero comprar pintura para 40 metros.', 'Marta <marta@nueva.example>', 'Hola'));
    expect($rows())->toBe(1);
});

it('el chat de la web sigue igual', function () {
    $chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->whatsapp->id ?? $this->email->id, 'status' => 'open']));
    expect(($this->in)(fn () => ChatIdentity::of($chat)))->toBeNull();
});
