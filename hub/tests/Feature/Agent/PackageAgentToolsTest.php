<?php

use App\Domain\Bookings\Chat\BookingAgentTools;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\ManualSale;
use App\Domain\Bookings\Packages\SellPackage;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ChatBookingFixtures.php';

/*
 * Los paquetes para el agente (0.83.0, docs/diseno/paquetes-sesiones.md §4): cuántas le quedan, los que se venden y su enlace de pago. Un
 * negocio sin paquetes tiene las herramientas y las reglas de siempre; las cifras salen del sistema; y el enlace solo lo manda si el
 * negocio dejó que la IA cobre.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    cbrSetUp($this);
    $this->pack = fn (array $more = []): BookingPackage => ($this->in)(fn () => BookingPackage::query()->create($more + ['workspace_id' => $this->ws->id, 'name' => '5 horas de soporte', 'service_ids' => [$this->hours->id],
        'sessions' => 5, 'price' => '350000', 'valid_days' => 90, 'return_hours' => 24, 'offer_when' => 'Pide ayuda más de una vez al mes']));
    $this->has = fn (BookingPackage $p, array $sale = []): PackagePurchase => ($this->in)(fn () => app(SellPackage::class)->register($this->ws, $p, $this->contact,
        new ManualSale(...$sale + ['amount' => '350000', 'method' => 'cash']), $this->userWith2fa()->id));
    $this->charges = fn (array $more = []) => ($this->in)(fn () => AgentSettings::query()->where('workspace_id', $this->ws->id)->firstOrFail()->forceFill(['charges' => $more + ['enabled' => true]])->save());
    $this->links = fn (): int => ($this->in)(fn () => PaymentLink::query()->where('created_via', 'ai')->count());
});

/** @return array<string, AiTool> */
function patTools($test, ?Conversation $chat = null, bool $organizing = true, bool $isTest = false, ?AgentRun &$run = null): array
{
    return ($test->in)(function () use ($test, $chat, $organizing, $isTest, &$run): array {
        $run = new AgentRun($test->ws, AgentSettings::query()->where('workspace_id', $test->ws->id)->firstOrFail(), $test->site, $isTest ? null : ($chat ?? $test->chat)->fresh(), $isTest ? null : $test->contact->fresh(), $isTest);
        $run->organizing = $organizing;

        return collect(app(BookingAgentTools::class)->for($run))->keyBy('name')->all();
    });
}

/** @return array<string, mixed> */
function patCall($test, string $tool, array $in = [], ?Conversation $chat = null, ?AgentRun &$run = null): array
{
    $tools = patTools($test, $chat, run: $run);

    return ($test->in)(fn () => ($tools[$tool]->handler)($in));
}

function patWeb($test): Conversation
{
    $account = ($test->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $test->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'status' => 'active', 'external_id' => 'web-1']));

    return cbrChat($test, $account);
}

const PAT_BEFORE = ['list_booking_services', 'offer_appointment_slots', 'my_appointments', 'reschedule_appointment', 'cancel_appointment'];

it('sin paquetes, las herramientas y las reglas del agente son las de siempre, aunque pueda cobrar', function () {
    $prompt = fn (array $tools): string => ($this->in)(fn () => app(PromptBuilder::class)->system($this->ws, AgentSettings::current($this->ws->id), Channel::WhatsApp, $tools));
    ($this->charges)();
    expect(array_keys(patTools($this)))->toBe(PAT_BEFORE)->and($prompt(PAT_BEFORE))->not->toContain('aquetes')->not->toContain('sesiones trae');

    ($this->charges)(['enabled' => false]);
    ($this->pack)();
    expect(array_keys(patTools($this)))->toBe([...PAT_BEFORE, 'my_packages', 'list_packages'])
        ->and($prompt([...PAT_BEFORE, 'my_packages', 'list_packages']))->toContain('responde con my_packages tal cual, sin sumar ni restar')->toContain('Si lo quiere, pásala al equipo (ready_to_buy)')->not->toContain('send_package_link');
    ($this->charges)();
    expect(array_keys(patTools($this)))->toBe([...PAT_BEFORE, 'my_packages', 'list_packages', 'send_package_link'])
        ->and($prompt([...PAT_BEFORE, 'my_packages', 'list_packages', 'send_package_link']))->toContain('usa send_package_link y comparte el enlace')
        // En una sugerencia o un seguimiento no crea enlaces.
        ->and(array_keys(patTools($this, organizing: false)))->toBe([...PAT_BEFORE, 'my_packages', 'list_packages']);

    // Si ya no se vende ninguno, quien tiene uno igual sabe cuánto le queda.
    ($this->in)(fn () => BookingPackage::query()->update(['on_chat' => false]));
    expect(array_keys(patTools($this)))->toBe([...PAT_BEFORE, 'my_packages'])->and($prompt([...PAT_BEFORE, 'my_packages']))->toContain('my_packages')->not->toContain('list_packages');
});

it('dice lo que tiene con las cifras del sistema', function () {
    $p = ($this->pack)();
    ($this->has)($p, ['alreadyUsed' => 2]);
    expect(patCall($this, 'my_packages'))->toMatchArray(['packages' => [['name' => '5 horas de soporte', 'status' => 'active', 'total' => 5, 'used' => 2, 'available' => 3, 'left' => 'Te quedan 3 de 5.',
        'expires' => 'Vence el 4 de abril.', 'services' => ['Soporte por horas']]]]);
    // Uno por pagar: no le quedan sesiones, le falta el pago.
    $sale = ($this->in)(fn () => app(SellPackage::class)->link($this->ws, $p, $this->contact, 'inbox', $this->chat));
    expect(patCall($this, 'my_packages')['packages'][1])->toBe(['name' => '5 horas de soporte', 'status' => 'waiting_payment', 'price' => '350000.00', 'currency' => 'COP', 'services' => ['Soporte por horas'], 'payment_link' => $sale->link->url]);
    $sale->link->forceFill(['processing_at' => now()])->save();
    expect(patCall($this, 'my_packages')['packages'][1])->toMatchArray(['status' => 'processing'])->not->toHaveKey('payment_link');
});

it('ofrece los que se venden por el chat, con sus valores ya hechos', function () {
    ($this->pack)();
    ($this->pack)(['name' => 'Solo en la página', 'on_chat' => false]);
    ($this->pack)(['name' => 'En pausa', 'active' => false]);
    $out = patCall($this, 'list_packages');
    expect($out['packages'])->toHaveCount(1)->and($out['packages'][0])->toMatchArray(['name' => '5 horas de soporte', 'sessions' => 5, 'services' => ['Soporte por horas'], 'price' => '350000.00', 'currency' => 'COP',
        'price_per_session' => '70000.00', 'saves_per_session' => '10000.00', 'valid' => 'Sirve 90 días desde que lo pagas.', 'offer_when' => 'Pide ayuda más de una vez al mes'])
        ->and($out['note'])->toContain('Tú no puedes mandar el enlace de pago')->toContain('ready_to_buy');
    ($this->charges)();
    expect(patCall($this, 'list_packages')['note'])->toContain('usa send_package_link');
});

it('manda el enlace una sola vez, con los topes de los cobros de la IA', function () {
    $p = ($this->pack)();
    ($this->charges)(['per_person' => 1]);
    $out = patCall($this, 'send_package_link', ['package_id' => $p->publicId()], run: $run);
    $link = ($this->in)(fn () => PaymentLink::query()->sole());
    expect($out)->toMatchArray(['ok' => true, 'name' => '5 horas de soporte', 'price' => '350000.00', 'url' => $link->url])->and($run->requiredLink)->toBe($link->url)->and($run->charge?->id)->toBe($link->id)
        ->and($link->only(['created_via', 'conversation_id', 'contact_id']))->toBe(['created_via' => 'ai', 'conversation_id' => $this->chat->id, 'contact_id' => $this->contact->id]);
    expect(patCall($this, 'send_package_link', ['package_id' => $p->publicId()])['url'])->toBe($link->url)->and(($this->links)())->toBe(1);

    $other = ($this->pack)(['name' => '10 horas de soporte', 'sessions' => 10]);
    expect(patCall($this, 'send_package_link', ['package_id' => $other->publicId()]))->toMatchArray(['ok' => false])->and(($this->links)())->toBe(1);
    // Lo que alguien empezó en la página con este número no es el enlace de esta persona: el de la IA sería otro y cuenta para el tope.
    ($this->in)(fn () => app(SellPackage::class)->link($this->ws, $other, $this->contact, 'booking', clientId: (string) Str::uuid(), reuse: false));
    expect(patCall($this, 'send_package_link', ['package_id' => $other->publicId()])['note'])->toContain('máximo de cobros')->and(($this->links)())->toBe(1);
    $link->forceFill(['processing_at' => now()])->save();
    expect(patCall($this, 'send_package_link', ['package_id' => $p->publicId()])['note'])->toContain('no pague otra vez')
        ->and(patCall($this, 'send_package_link', ['package_id' => 'pkg_'.Str::ulid()])['ok'])->toBeFalse();
    // Uno que se dejó de vender mientras hablaban.
    $tools = patTools($this);
    $other->forceFill(['active' => false])->save();
    expect(($this->in)(fn () => ($tools['send_package_link']->handler)(['package_id' => $other->publicId()]))['ok'])->toBeFalse()->and(($this->links)())->toBe(1);
});

it('en la prueba del panel no crea nada; si la pasarela falla, sigue el equipo', function () {
    $p = ($this->pack)();
    ($this->charges)();
    $tools = patTools($this, isTest: true);
    expect(($this->in)(fn () => ($tools['send_package_link']->handler)(['package_id' => $p->publicId()])))->toMatchArray(['ok' => true])->not->toHaveKey('url')
        ->and(($this->in)(fn () => ($tools['my_packages']->handler)([]))['packages'])->toBe([])->and(($this->in)(fn () => PackagePurchase::query()->count()))->toBe(0);
    $this->mpFails = true;
    expect(patCall($this, 'send_package_link', ['package_id' => $p->publicId()])['note'])->toContain('pasa el chat')->and(($this->in)(fn () => PackagePurchase::query()->count()))->toBe(0);
});

it('en el chat de la web no dice lo que tiene otra persona, solo lo que se compró ahí mismo', function () {
    $p = ($this->pack)();
    ($this->charges)(['per_person' => 5]);
    $web = patWeb($this);
    $nobody = patCall($this, 'my_packages', chat: $web);
    ($this->has)($p);
    $hers = ($this->in)(fn () => app(SellPackage::class)->link($this->ws, $p, $this->contact, 'inbox', $this->chat));
    $out = patCall($this, 'my_packages', chat: $web);
    expect($out)->toBe($nobody)->and($out['packages'])->toBe([])->and($out['personal_link_note'])->toContain('no digas si tiene paquetes')->and($out['personal_link_url'])->toContain('/reservar/mi-enlace')
        ->and(cbrTool($this, 'list_booking_services', chat: $web)[0])->toHaveKey('personal_link_url');

    // Compra desde ahí: es otro enlace, no el que ella ya tenía, y repetirlo da el mismo.
    $url = patCall($this, 'send_package_link', ['package_id' => $p->publicId()], $web)['url'];
    expect($url)->not->toBe($hers->link->url)->and(patCall($this, 'send_package_link', ['package_id' => $p->publicId()], $web)['url'])->toBe($url)->and(($this->links)())->toBe(1);
    $mine = patCall($this, 'my_packages', chat: $web);
    expect(array_column($mine['packages'], 'payment_link'))->toBe([$url])->and($mine['personal_link_note'])->toContain('Solo salen los que compró en este mismo chat');
});

it('una respuesta con sus cifras sale; una inventada, no', function () {
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $say = function (string $text): AgentTurn {
        $inbound = ($this->in)(fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->chat->channel_account_id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.Str::random(8), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $this->chat->id]));
        ($this->in)(fn () => app(ConversationAgent::class)->onInbound($this->chat->fresh(), $inbound));

        return ($this->in)(fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());
    };
    $p = ($this->pack)();
    ($this->charges)();
    ($this->has)($p, ['alreadyUsed' => 2, 'expiresOn' => CarbonImmutable::parse('2027-03-21')]);
    FakeAiGateway::install()->callTool('my_packages', [])->reply('Te quedan 3 de 5 horas y vencen el 21 de marzo. ¿Agendamos una?');
    expect($say('¿Cuántas horas me quedan?')->status)->toBe('replied')->and(cbrLast($this)['text'])->toContain('Te quedan 3 de 5');

    FakeAiGateway::install()->callTool('send_package_link', ['package_id' => $p->publicId()])->reply('¡Claro! El paquete de 5 horas de soporte vale $350.000. Aquí puedes pagarlo.');
    expect($say('Quiero comprar otro paquete')->status)->toBe('replied')->and(cbrLast($this)['text'])->toContain('$350.000')->toContain('https://go.test/c/');

    FakeAiGateway::install()->callTool('my_packages', [])->reply('Te quedan 9 horas.')->reply('Te quedan 9 horas.')->reply('Te quedan 9 horas.');
    expect($say('¿Y ahora cuántas?')->status)->not->toBe('replied');
});

it('los cobros del agente se pueden prender sin una lista si hay paquetes en venta', function () {
    $url = "/api/w/{$this->ws->publicId()}/agent/settings";
    $this->actingAs($this->owner)->putJson($url, ['draft' => true, 'charges' => ['enabled' => true, 'items' => []]])->assertStatus(422);
    ($this->pack)();
    $this->getJson($url)->assertOk()->assertJsonPath('services.booking.packages', ['5 horas de soporte']);
    $this->putJson($url, ['draft' => true, 'charges' => ['enabled' => true, 'items' => []]])->assertOk();
});

it('al agente se le dice qué precio lleva IVA, para que lo escriba y no lo calcule', function () {
    $pack = ($this->pack)();
    $plain = json_encode([patCall($this, 'list_packages'), patCall($this, 'list_booking_services')]);
    expect($plain)->not->toContain('IVA');
    ($this->in)(fn () => $pack->forceFill(['plus_tax' => true])->save());
    ($this->in)(fn () => $this->hours->forceFill(['plus_tax' => true])->save());
    foreach (['list_packages', 'list_booking_services'] as $tool) {
        $said = json_encode(patCall($this, $tool), JSON_UNESCAPED_UNICODE);
        expect($said)->toContain('"plus_tax":true')->toContain('No calcules el impuesto');
    }
});
