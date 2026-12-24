<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Intelligence\Ai\Agent\Actions\HandOverOrderCheck;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRules;
use App\Domain\Intelligence\Ai\Agent\Jobs\LookAtOrder;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellOrderNews;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Agent\Support\OrderCheckFixtures;

/*
 * «Te confirmo y vuelvo» con un pedido (0.87.0, docs/diseno/agente-pregunta-equipo.md §3): las carreras, dónde no aplica y qué pasa con
 * la promesa cuando a la persona la unen con otra o pide que borren sus datos.
 */
uses(OrderCheckFixtures::class);

beforeEach(function () {
    $this->setUpOrderChecks();
    $this->told = '¡Buenas noticias! Tu pedido 10683 ya salió con Servientrega, guía SV123456.';
});

it('solo la ofrece donde la puede cumplir', function (Closure $given, bool $looks) {
    $given->call($this);
    $ai = FakeAiGateway::install();
    ($looks ? $ai->callTool('get_order_status', ['order_number' => '10683']) : $ai)->reply($looks ? 'Está en preparación. Te aviso por aquí cuando salga.' : 'Un momento, por favor.');
    $this->says('¿Cómo va mi pedido 10683?');
    expect($ai->requests)->not->toBe([])->and($ai->requests[0]['tools'])->not->toContain('check_later')->and($ai->requests[0]['request']->system)->not->toContain('check_later')
        ->and(($this->in)(fn () => OrderCheck::query()->count()))->toBe(0);
})->with([
    'en modo sugerencia la manda una persona' => [function () {
        ($this->in)(fn () => AgentSettings::query()->update(['default_mode' => 'assist']));
    }, true],
    'con la habilidad Pedidos apagada' => [function () {
        ($this->in)(fn () => AgentSettings::query()->update(['skills' => json_encode(['orders' => false])]));
    }, false],
    'en un sitio sin tienda' => [function () {
        $this->shop->forceFill(['platform' => 'wordpress'])->save();
    }, false],
]);

it('en el chat de la web y en «Pruébalo» no queda de avisar', function () {
    $this->says('Hola');
    ($this->in)(fn () => ChannelAccount::query()->whereKey($this->chat()->channel_account_id)->update(['channel' => 'web']));
    $ai = FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?');
    $this->attend($this->arrives('¿Cómo va mi pedido?'));
    expect($ai->requests)->toHaveCount(1)->and($ai->requests[0]['tools'])->toContain('get_order_status')->not->toContain('check_later');

    $ai = FakeAiGateway::install()->reply('¿Me das el número?');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => '¿Cómo va mi pedido?']]])->assertOk();
    expect($ai->requests)->toHaveCount(1)->and($ai->requests[0]['tools'])->not->toContain('check_later');
});

it('mientras lo espera no sale un seguimiento, ni se cierra solo, ni lo cierra la IA', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['follow_up' => json_encode(['enabled' => true, 'steps' => [4], 'best_hour' => false] + FollowUpRules::starter()), 'organize' => json_encode(['close' => ['enabled' => true]])]));
    $this->ws->forceFill(['settings' => ['inbox' => ['service' => ServiceLevel::normalize(['idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 2, 'close_hours' => 3]])]]])->save();
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->callTool('check_later', ['order_number' => '10683', 'waiting_for' => 'shipment'])
        ->callTool('close_conversation', ['reason' => 'Ya tiene lo que necesitaba.'])->reply('Todavía no ha salido. Te aviso por aquí apenas salga. ¡Feliz día!');
    $this->says('¿Ya salió mi pedido 10683? Gracias, eso era todo');
    expect($this->chat()->status)->toBe('open')->and($this->check()->status)->toBe('pending')
        ->and(DB::table('ai_agent_turns')->orderByDesc('id')->value('validation'))->toContain('waiting_order');

    $ai = FakeAiGateway::install();
    foreach ([3, 3, 3] as $hours) {
        $this->travel($hours)->hours();
        $this->artisan('igr:inbox:idle')->assertSuccessful();
        $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    }
    $plan = fn () => ($this->in)(fn () => FollowUpPlan::for($this->ws, $this->chat(), AgentFollowUp::rules(AgentConfig::published($this->ws->id), $this->chat())));
    expect($this->received())->toHaveCount(1)->and($ai->requests)->toBe([])->and($this->chat()->status)->toBe('open')->and($plan()->stopped)->toBe('promise');
    ($this->in)(fn () => OrderCheck::query()->update(['status' => 'told']));
    expect($plan()->stopped)->toBeNull();
});

it('si además pasa el chat, la novedad se la dice a quien lo tenga', function () {
    $this->hubOrder('processing');
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->callTool('check_later', ['order_number' => '10683', 'waiting_for' => 'shipment'])
        ->callTool('handoff_to_human', ['reason' => 'customer_request', 'summary' => 'Quiere cambiar la dirección.'])->reply('Está en preparación y te aviso apenas salga. Te paso con alguien del equipo para lo de la dirección.');
    $this->says('¿Ya salió mi pedido 10683? Y páseme con una persona');
    $check = $this->check();
    expect($this->chat()->ai_mode)->toBe('off')->and($check->status)->toBe('pending');
    ($this->in)(fn () => Notice::query()->delete());
    $this->ships('shipped');
    FakeAiGateway::install()->reply('No debería salir.');
    $this->review();
    expect($this->received())->toHaveCount(1)->and($check->refresh()->status)->toBe('team')->and($check->reason)->toBe('taken')
        ->and(($this->in)(fn () => ConversationNote::query()->orderByDesc('id')->first()->body))->toContain('10683')->toContain('ya salió')
        ->and(($this->in)(fn () => Notice::query()->sole()->title))->toBe('Avísale a Ana de su pedido 10683: ya salió');
});

it('dos revisiones a la vez no mandan dos trabajos', function () {
    $this->hubOrder('processing');
    $this->promise();
    $this->promise(number: '10684');
    $this->ships('shipped');
    $this->travel(121)->minutes();
    Queue::fake([TellOrderNews::class, LookAtOrder::class]);
    $this->artisan('igr:agent:order-checks')->assertSuccessful();
    $this->artisan('igr:agent:order-checks')->assertSuccessful();
    Queue::assertPushed(TellOrderNews::class, 1); // la del 10683, que ya salió
    Queue::assertPushed(LookAtOrder::class, 1);   // la del 10684
    // Si el trabajo se perdió, la siguiente revisión lo manda otra vez.
    $this->travel(20)->minutes();
    $this->artisan('igr:agent:order-checks')->assertSuccessful();
    Queue::assertPushed(TellOrderNews::class, 2);
});

it('el proceso se cae después de enviar: la novedad no sale dos veces', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->ships('shipped');
    FakeAiGateway::install()->reply($this->told);
    $this->review();
    expect($check->refresh()->status)->toBe('told');
    // Como si no hubiera alcanzado a anotar que ya la dio.
    ($this->in)(fn () => OrderCheck::query()->whereKey($check->id)->update(['status' => 'pending', 'telling_at' => null]));
    $ai = FakeAiGateway::install()->reply('No debería salir.');
    $this->review();
    expect($ai->requests)->toBe([])->and($this->received())->toHaveCount(2)->and($check->refresh()->status)->toBe('told');

    // Lo mismo con el texto fijo: lleva la clave de la promesa.
    ($this->in)(fn () => OrderCheck::query()->whereKey($check->id)->update(['status' => 'pending', 'telling_at' => null, 'reply_turn_id' => null]));
    ($this->in)(fn () => Message::query()->where('direction', 'out')->update(['created_at' => now()->subDays(3)]));
    FakeAiGateway::install()->failWith('budget');
    $this->review();
    ($this->in)(fn () => OrderCheck::query()->whereKey($check->id)->update(['status' => 'pending', 'telling_at' => null]));
    FakeAiGateway::install()->failWith('budget');
    ($this->in)(fn () => Message::query()->where('direction', 'out')->update(['created_at' => now()->subDays(3)]));
    $this->review();
    expect($this->received())->toHaveCount(3);
});

it('la guía llega en el mismo minuto de la última revisión: gana la novedad', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    ($this->in)(fn () => $check->forceFill(['attempts' => 2, 'next_at' => now()->subMinute()])->save());
    // La tienda no contesta y, mientras tanto, el plugin manda la guía.
    $this->store = [];
    Queue::fake([LookAtOrder::class]);
    $this->review();
    $this->ships('shipped');
    ($this->in)(fn () => app()->call([new LookAtOrder($this->ws->id, $check->id), 'handle']));
    expect($this->received())->toHaveCount(1)->and($check->refresh()->status)->toBe('pending');
    FakeAiGateway::install()->reply($this->told);
    $this->review();
    expect(last($this->received()))->toBe($this->told)->and($check->refresh()->status)->toBe('told')->and($this->chat()->handoff_reason)->toBeNull();
});

it('si la IA está contestando en ese chat, no se le cruza', function () {
    $check = $this->promise();
    ($this->in)(fn () => $check->forceFill(['attempts' => 2])->save());
    $lock = Cache::lock('igr-agent:conversation:'.$check->conversation_id, 60);
    $lock->get();
    expect(($this->in)(fn () => app(HandOverOrderCheck::class)->noNews($check->refresh(), null)))->toBe('busy')->and($check->refresh()->status)->toBe('pending');
    $lock->release();
    expect(($this->in)(fn () => app(HandOverOrderCheck::class)->noNews($check->refresh(), null)))->toBe('handoff')
        ->and(($this->in)(fn () => app(HandOverOrderCheck::class)->noNews($check->refresh(), null)))->toBe('skipped')->and($this->received())->toHaveCount(2);
});

it('si el proceso se cae a mitad de la última revisión, el cliente igual se entera, una sola vez', function () {
    $check = $this->promise();
    ($this->in)(fn () => $check->forceFill(['attempts' => 2, 'next_at' => now()->subMinute()])->save());
    $this->sendingBreaksOnce();
    try {
        $this->artisan('igr:agent:order-checks');
    } catch (RuntimeException) {
        // con la cola en el mismo proceso, la falla del trabajo llega hasta aquí
    }
    expect($check->refresh()->status)->toBe('pending')->and($this->received())->toHaveCount(1)->and($this->chat()->handoff_reason)->toBeNull();
    $this->review(31);
    $this->review(31);
    expect($check->refresh()->status)->toBe('expired')->and($this->received())->toHaveCount(2)->and($this->chat()->handoff_reason)->toBe('promise_pending');
});

it('alguien toma el chat justo antes: la IA no escribe y se lo dice a esa persona', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->ships('shipped');
    $this->travel(10)->minutes();
    Queue::fake([TellOrderNews::class]);
    $this->artisan('igr:agent:order-checks')->assertSuccessful();
    ($this->in)(fn () => app(UpdateConversation::class)->take($this->chat(), $this->owner->id));
    $ai = FakeAiGateway::install()->reply('No debería salir.');
    ($this->in)(fn () => app()->call([new TellOrderNews($this->ws->id, $check->id), 'handle']));
    expect($ai->requests)->toBe([])->and($this->received())->toHaveCount(1)->and($check->refresh()->status)->toBe('team')->and($check->reason)->toBe('taken');
});

it('una persona escribe mientras la IA redacta: no salen los dos', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->ships('shipped');
    FakeAiGateway::install()->during(function () {
        $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}/messages",
            ['type' => 'text', 'text' => 'Ana, tu pedido ya salió, guía SV123456', 'client_id' => (string) str()->uuid()])->assertSuccessful();
    })->reply($this->told);
    $this->review();
    $this->review();
    expect($this->received())->toHaveCount(2)->and(last($this->received()))->toBe('Ana, tu pedido ya salió, guía SV123456')->and($check->refresh()->status)->toBe('already_told');
});

it('a quien se bloqueó no se le escribe, y si la promesa nunca salió no queda de nada', function () {
    $check = $this->promise();
    ($this->in)(fn () => Conversation::query()->update(['blocked_at' => now(), 'blocked_scope' => 'block']));
    $this->hubOrder('processing');
    $this->ships('shipped');
    $this->review();
    expect($this->received())->toHaveCount(1)->and($check->refresh()->status)->toBe('canceled');

    // El mensaje con la promesa no salió: el cliente no la leyó.
    ($this->in)(fn () => Conversation::query()->update(['blocked_at' => null, 'blocked_scope' => null]));
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10684'])->during(function () {
        ($this->in)(fn () => ChannelAccount::query()->update(['status' => 'disabled']));
    })->reply('Está en preparación. Te aviso por aquí cuando salga.');
    $this->says('¿Y el 10684?');
    expect($this->received())->toHaveCount(1)->and($this->check()->order_number)->toBe('10684')->and($this->check()->status)->toBe('canceled');
});

it('si unen el chat con otro mientras se espera, la novedad sale por el que queda', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $asked = $this->chat();
    $other = ($this->in)(function () use ($asked) {
        $twin = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana María', 'country' => 'CO', 'phone' => '+573001234567']);

        return Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $twin->id, 'channel_account_id' => $asked->channel_account_id, 'status' => 'open', 'ai_mode' => 'auto',
            'opened_at' => now(), 'last_inbound_at' => now()->addMinute(), 'last_message_at' => now()->addMinute(), 'window_expires_at' => now()->addHours(20)]);
    });
    ($this->in)(fn () => app(MergeContacts::class)->handle($this->contact->fresh(), Contact::query()->findOrFail($other->contact_id), 'manual', $this->owner->id));
    expect($check->refresh()->conversation_id)->toBe($other->id)->and($check->contact_id)->toBe($this->contact->id);
    $this->ships('shipped');
    FakeAiGateway::install()->reply($this->told);
    $this->review();
    expect(last($this->received()))->toBe($this->told)->and($check->refresh()->status)->toBe('told');
});

it('al borrar a la persona se va la promesa, y entra en lo que pide exportar', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact));
    expect($export['ai_order_checks'])->toHaveCount(1)->and($export['ai_order_checks'][0])->toMatchArray(['order_number' => '10683', 'waiting_for' => 'shipment', 'status' => 'pending']);

    $counts = ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->fresh()));
    expect($counts['ai_order_checks'])->toBe(1)->and(DB::table('ai_order_checks')->count())->toBe(0);
    $sent = count($this->received());
    ($this->in)(fn () => app()->call([new TellOrderNews($this->ws->id, $check->id), 'handle']));
    ($this->in)(fn () => app()->call([new LookAtOrder($this->ws->id, $check->id), 'handle']));
    $this->review();
    expect($this->received())->toHaveCount($sent);
});

it('las promesas viejas se borran con los demás registros del agente', function () {
    $this->promise();
    DB::table('ai_order_checks')->update(['created_at' => now()->subDays(181), 'status' => 'told']);
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(($this->in)(fn () => OrderCheck::query()->count()))->toBe(0);
});
