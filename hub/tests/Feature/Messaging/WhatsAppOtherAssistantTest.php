<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Flows\Actions\EnrollContacts;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/OtherAssistantHelpers.php';

/*
 * 0.87.0, punto 8 (docs/diseno/agente-pregunta-equipo.md): otro asistente conectado en Meta (por ejemplo, el agente de IA de
 * Meta) se queda con un número de WhatsApp o con uno de sus chats. Lo que llega «en espera» se ve en la bandeja sin que
 * conteste la IA ni una automatización; se avisa una vez a quien administra, con los pasos para recuperarlo; un envío
 * rechazado (131070) dice por qué; y todo se quita solo cuando los mensajes vuelven a llegar aquí.
 *
 * Los avisos imitan los de la documentación de Meta (Conversation Routing, leída el 24-dic-2026): los campos `standby` y
 * `messaging_handovers` y el error 131070.
 */

uses(MessagingFixtures::class);

beforeEach(fn () => oaSetUp($this));

it('lo que llega en espera se ve en el chat y no lo contesta la IA ni una automatización; se avisa una sola vez', function () {
    oaAgent($this);
    $ai = FakeAiGateway::install()->reply('Hola, ¿en qué te ayudo?');
    oaFlow($this, ['event' => 'whatsapp.inbound'], [['id' => 'r1', 'type' => 'chat_reply', 'config' => ['text' => 'Gracias por escribir']]], [['from' => 'trigger', 'to' => 'r1']]);
    $settings = (array) ($this->ws->fresh()->settings ?? []);
    $settings['inbox'] = ['auto_reply' => ['welcome' => ['enabled' => true, 'text' => null], 'away' => ['enabled' => true, 'text' => null], 'reply_minutes' => 30]];
    $this->ws->forceFill(['settings' => $settings])->save();

    oaWaiting($this, '¿Tienen pintura azul?');
    oaWaiting($this, '¿Tienen pintura azul?'); // Meta reintenta
    $this->travel(1)->minutes();
    oaWaiting($this, 'De galón', 'wamid.SB2');

    $rows = ($this->in)(fn () => Message::query()->orderBy('created_at')->get());
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->direction)->toBe('in')->and($rows[0]->payload)->toMatchArray(['type' => 'text', 'text' => '¿Tienen pintura azul?', 'standby' => true, 'no_ai' => true])
        ->and($ai->requests)->toBe([])->and($this->sends)->toBe([])
        ->and(($this->in)(fn () => FlowRun::query()->count()))->toBe(0)
        ->and(($this->in)(fn () => Message::query()->where('idempotency_key', 'like', AutoReply::KEY_PREFIX.'%')->count()))->toBe(0);
    // El hecho sí queda en la analítica (sin el texto): la persona escribió.
    expect($this->chRows($this->ws, "SELECT count() AS n FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'whatsapp.inbound'")[0]['n'] ?? 0)->toEqual(2);

    // El chat dice quién lo tiene y su historia, una sola vez.
    $detail = oaDetail($this);
    expect($detail['other_assistant'])->not->toBeNull()->and(collect($detail['messages'])->pluck('text')->all())->toBe(['¿Tienen pintura azul?', 'De galón'])
        ->and(collect($detail['events'])->where('kind', 'other_assistant')->pluck('data.state')->all())->toBe(['taken'])
        ->and($detail['ai_status']['no_reply'])->toBeNull();
    // El número también, con lo que pasa y sin decir que está dañado.
    $card = oaCard($this);
    expect($card['other_assistant'])->toMatchArray(['level' => 'all', 'visible' => true])->and($card['problem'])->toBeNull()->and($card['status'])->toBe('active');
    expect(oaAlerts($this))->toHaveCount(1)->and(oaAlerts($this)[0])->toMatchArray(['kind' => 'channel', 'state' => 'other_assistant', 'id' => $this->wa->publicId()]);
    expect(oaMails('other_assistant'))->toBe(1)
        ->and(DB::table('notices')->where('workspace_id', $this->ws->id)->where('kind', 'connection.alert')->count())->toBe(1);

    // Aunque alguien vuelva a despertar al agente (una tarea atrasada, el rescate de chats), no contesta.
    $last = ($this->in)(fn () => Message::query()->where('direction', 'in')->latest('created_at')->first());
    ($this->in)(fn () => RunConversationAgent::dispatchSync($this->ws->id, oaChat($this)->id, $last->id));
    expect($ai->requests)->toBe([])->and($this->sends)->toBe([]);
});

it('lo que contestó el otro asistente se ve con su nombre, sin contar como del equipo ni como nuestro', function () {
    oaWaiting($this, '¿Tienen pintura azul?');
    expect(oaChat($this)->awaiting_since)->not->toBeNull();
    $this->travel(5)->seconds();
    oaAnswered($this, ['type' => 'text', 'text' => ['body' => 'Sí, tenemos azul en galón.']]);
    oaAnswered($this, ['type' => 'text', 'text' => ['body' => 'Sí, tenemos azul en galón.']]); // Meta reintenta
    $this->travel(5)->seconds();
    oaAnswered($this, ['type' => 'image', 'image' => ['link' => 'https://otro.test/azul.jpg', 'caption' => 'Este es']], 'wamid.OA2');
    oaAnswered($this, ['type' => 'template', 'template' => ['name' => 'seguimiento_1', 'language' => ['code' => 'es']]], 'wamid.OA3');

    $echoes = ($this->in)(fn () => Message::query()->where('direction', 'out')->orderBy('id')->get());
    expect($echoes->pluck('source_type')->unique()->all())->toBe([OtherAssistant::SOURCE])->and($echoes)->toHaveCount(3)
        ->and($echoes->pluck('sent_at')->filter()->all())->toBe([]);
    $detail = oaDetail($this);
    $shown = collect($detail['messages'])->where('direction', 'out')->values();
    expect($shown->pluck('author.kind')->unique()->all())->toBe(['other'])->and($shown[0]['author']['name'])->toBe('Otro asistente')
        ->and($shown[0]['text'])->toBe('Sí, tenemos azul en galón.')->and($shown[1])->toMatchArray(['type' => 'image', 'text' => 'Este es'])
        ->and($shown[2])->toMatchArray(['type' => 'template', 'template' => 'seguimiento_1']);
    // No es una respuesta de una persona: ni pausa la IA ni mide el tiempo del equipo; y ya no espera respuesta.
    $chat = oaChat($this);
    expect($chat->ai_hold)->toBeNull()->and($chat->first_response_seconds)->toBeNull()->and($chat->awaiting_since)->toBeNull();
    // Ni se baja nada de la dirección que puso el otro asistente, ni sale un evento de mensaje enviado.
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'otro.test'));
    expect($this->chRows($this->ws, "SELECT count() AS n FROM events WHERE workspace_id = {workspace_id:UInt32} AND event LIKE 'message.%'")[0]['n'] ?? 0)->toEqual(0);
    // En la lista de chats se lee quién lo escribió.
    $row = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations")->assertOk()->json('data.0');
    expect($row['other_assistant'])->not->toBeNull()->and($row['preview']['author']['kind'] ?? null)->toBe('other');
});

it('mientras otro asistente tiene el chat, la IA y las automatizaciones no mandan mensajes; una persona sí puede intentarlo', function () {
    oaWaiting($this, 'Hola');
    expect(oaService($this, 'ia'))->status->toBe(DispatchResult::DENIED)->reason->toBe(PolicyDecision::OTHER_ASSISTANT)
        ->and(oaService($this, 'sistema', source: 'system')->status)->toBe(DispatchResult::DENIED)
        ->and(oaService($this, 'flujo', source: 'flow')->status)->toBe(DispatchResult::DENIED)
        ->and($this->sends)->toBe([]);
    expect(oaService($this, 'persona', person: true)->sent())->toBeTrue()->and($this->sends)->toHaveCount(1);
    // Un aviso con plantilla (el pedido, la cita) no es contestar el chat: sigue saliendo.
    $notice = ($this->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Utility, 'system', templateId: 'tpl_wa', idempotencyKey: 'aviso')));
    expect($notice->sent())->toBeTrue()->and($this->sends)->toHaveCount(2);

    // Pasadas 24 horas sin que el cliente escriba, Meta deja libre el chat: ya no lo tiene nadie.
    $this->travel(25)->hours();
    expect(OtherAssistant::holds(oaChat($this)))->toBeFalse()->and(oaDetail($this)['other_assistant'])->toBeNull();
});

it('un envío rechazado porque otra app tiene el chat (131070) lo dice en palabras y no daña el número ni frena campañas', function () {
    $campaign = ($this->in)(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Navidad', 'channel' => 'whatsapp', 'status' => 'sending', 'channel_account_id' => $this->wa->id]));
    oaDirect($this, 'Hola');
    $this->rejects = true;
    foreach (['uno', 'dos', 'tres', 'cuatro'] as $text) {
        oaWrites($this, $text);
    }

    $detail = oaDetail($this);
    $failed = collect($detail['messages'])->where('direction', 'out')->values();
    expect($failed)->toHaveCount(4)->and($failed[0]['status'])->toBe('failed')
        ->and($failed[0]['problem']['text'])->toContain('otro asistente')->not->toContain('131070')
        ->and($failed[0]['problem'])->toMatchArray(['fix' => 'other_assistant', 'retry' => false]);
    expect($this->wa->refresh())->problem->toBeNull()->send_failures->toBe(0)->status->toBe('active')
        ->and($campaign->refresh()->status)->toBe('sending')
        ->and(ChannelFault::fromCode('meta_cloud', '131070', null))->toBeNull();
    // Desde ahí el chat lo dice y el número también. Sin los campos nuevos marcados, puede que no lleguen los mensajes.
    expect($detail['other_assistant'])->not->toBeNull()->and(oaCard($this)['other_assistant'])->toMatchArray(['visible' => false])
        ->and(oaMails('problem'))->toBe(0)->and(oaMails('other_assistant'))->toBe(1);
});

it('el mismo rechazo también puede llegar después, en el estado del mensaje', function () {
    oaDirect($this, 'Hola');
    oaWrites($this, 'Hola, Ana');
    $id = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole()->provider_message_id);
    expect($id)->toBe('wamid.OUT1');
    oaWebhook($this, 'messages', ['metadata' => ['phone_number_id' => '1111'], 'statuses' => [['id' => $id, 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(),
        'recipient_id' => '573001234567', 'errors' => [['code' => 131070, 'title' => 'Message failed to send because another app is controlling this thread now.']]]]]);

    $detail = oaDetail($this);
    expect(collect($detail['messages'])->last()['problem']['text'])->toContain('otro asistente')->and($detail['other_assistant'])->not->toBeNull()
        ->and($this->wa->refresh()->problem)->toBeNull();
});

it('cuando los mensajes vuelven a llegar aquí, el chat y el número se liberan solos y se avisa una vez que volvieron', function () {
    oaAgent($this);
    oaWaiting($this, 'Hola');
    oaWaiting($this, 'Buenas', 'wamid.SBX', '573109998877');
    expect(oaCard($this)['other_assistant']['level'])->toBe('all');

    // Al día siguiente otro cliente escribe y llega aquí: el número volvió. Los que tenía el otro siguen con él hasta 24 horas.
    $this->travel(3)->hours();
    $ai = FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?')->reply('¡Hola de nuevo!');
    oaDirect($this, 'Hola', 'wamid.NEW1', '573155554433');
    oaDirect($this, 'Precio del galón', 'wamid.NEW2', '573155554433');
    expect($ai->requests)->not->toBe([])->and(oaCard($this)['other_assistant'])->toMatchArray(['level' => 'some'])
        ->and(oaAlerts($this))->toBe([])->and(oaMails('other_assistant_ok'))->toBe(1)->and(oaMails('other_assistant'))->toBe(1);
    expect(oaDetail($this)['other_assistant'])->not->toBeNull();

    // El primero vuelve a escribir y ya llega aquí: nuestra IA lo atiende.
    $this->travel(30)->hours();
    oaDirect($this, 'Hola otra vez', 'wamid.NEW3');
    $detail = oaDetail($this);
    expect($detail['other_assistant'])->toBeNull()
        ->and(collect($detail['events'])->where('kind', 'other_assistant')->pluck('data.state')->all())->toBe(['taken', 'returned'])
        ->and(oaCard($this)['other_assistant'])->toBeNull()
        ->and(oaMails('other_assistant_ok'))->toBe(1)->and(oaMails('other_assistant'))->toBe(1);
});

it('un cliente que ya estaba hablando aquí sigue aquí: eso no quiere decir que el número volvió', function () {
    oaDirect($this, 'Hola');
    $this->travel(10)->minutes();
    oaWaiting($this, 'Buenas', 'wamid.SBX', '573109998877'); // uno nuevo ya le llega al otro asistente
    $this->travel(5)->minutes();
    oaDirect($this, '¿Y el precio?', 'wamid.IN2'); // Ana seguía aquí desde antes
    expect(oaCard($this)['other_assistant']['level'])->toBe('all')->and(oaMails('other_assistant_ok'))->toBe(0)
        ->and(oaDetail($this)['other_assistant'])->toBeNull()
        ->and(oaService($this, 'ia')->sent())->toBeTrue(); // el chat de Ana es nuestro
});

it('con reparto mixto lo dice sin alarma: unos chats son del otro asistente y los demás llegan aquí', function () {
    oaDirect($this, 'Hola', 'wamid.D1', '573155550001');
    foreach (range(1, 4) as $day) {
        $this->travel(20)->hours();
        oaWaiting($this, 'Vengo del anuncio', 'wamid.SB'.$day, '5731000000'.$day.'0');
        $this->travel(5)->minutes();
        oaDirect($this, 'Hola', 'wamid.D1'.$day, '5731555500'.$day.'1');
    }
    expect(oaCard($this)['other_assistant']['level'])->toBe('some')->and(oaAlerts($this))->toBe([])
        ->and(oaMails('other_assistant'))->toBe(1)->and(oaMails('other_assistant_ok'))->toBe(1);
});

it('el chat que cambia de manos en Meta lo dice: otro lo tomó y otro nos lo pasó', function () {
    oaAgent($this);
    oaDirect($this, 'Quiero cotizar');
    ($this->in)(fn () => Message::query()->where('direction', 'out')->delete());
    oaHandover($this, 'control_taken', 'customer_service', 'escalation');
    expect(oaDetail($this)['other_assistant'])->not->toBeNull()->and(oaService($this, 'ia')->reason)->toBe(PolicyDecision::OTHER_ASSISTANT);

    $ai = FakeAiGateway::install()->reply('Con gusto te cotizo.');
    $this->travel(2)->minutes();
    oaWaiting($this, 'Me pasas con alguien', 'wamid.SB9');
    expect($ai->requests)->toBe([]);
    $this->travel(1)->minutes();
    oaHandover($this, 'control_passed', 'ai_agent', 'customer_service');
    $detail = oaDetail($this);
    expect($detail['other_assistant'])->toBeNull()
        ->and(collect($detail['events'])->where('kind', 'other_assistant')->pluck('data.state')->all())->toBe(['taken', 'passed'])
        // Lo último que escribió la persona quedó sin respuesta: ahora le toca a nuestra IA.
        ->and($ai->requests)->not->toBe([]);

    // De alguien que no conocemos: el chat aparece para que el equipo lo atienda.
    oaHandover($this, 'control_passed', 'ai_agent', 'customer_service', '573177778888');
    expect(($this->in)(fn () => Conversation::query()->count()))->toBe(2);
    // Que otro tome el chat de alguien que no conocemos no crea nada.
    oaHandover($this, 'control_taken', 'customer_service', 'escalation', '573177770000');
    expect(($this->in)(fn () => Conversation::query()->count()))->toBe(2);
});

it('el chat que devuelve otro asistente también cuenta para el tiempo máximo de respuesta (0.88.0)', function () {
    Queue::fake([ExtractLeadBrief::class, WatchResponseTime::class]);
    ($this->in)(fn () => $this->ws->forceFill(['settings' => array_replace_recursive((array) $this->ws->settings,
        ['inbox' => ['service' => ServiceLevel::normalize(['response' => ['enabled' => true, 'minutes' => 15, 'hours_only' => false]])]])])->save());
    oaWaiting($this, 'Me pasas con alguien', 'wamid.SB1');
    Queue::assertNotPushed(WatchResponseTime::class); // lo atiende otro
    $this->travel(3)->minutes();
    oaHandover($this, 'control_passed', 'ai_agent', 'customer_service');
    $job = Queue::pushed(WatchResponseTime::class)->sole();
    expect(now()->diffInMinutes($job->delay))->toBe(15.0);
    $this->travel(15)->minutes();
    ($this->in)(fn () => $job->handle(app(AssignConversation::class)));
    expect(DB::table('notices')->where('kind', 'conversation.response_late')->count())->toBeGreaterThan(0);
});

it('la automatización que esperaba la respuesta de la persona termina, aunque le haya escrito al otro asistente', function () {
    oaFlow($this, ['event' => 'lead.created'], [
        ['id' => 'w1', 'type' => 'wait_event', 'config' => ['event' => 'whatsapp.inbound', 'timeout' => ['value' => 2, 'unit' => 'days']]],
        ['id' => 'mal', 'type' => 'chat_reply', 'config' => ['text' => '¿Sigues ahí?']], ['id' => 'fin', 'type' => 'exit', 'config' => []],
    ], [['from' => 'trigger', 'to' => 'w1'], ['from' => 'w1', 'to' => 'fin', 'branch' => 'event'], ['from' => 'w1', 'to' => 'mal', 'branch' => 'timeout']]);
    ($this->in)(fn () => app(EnrollContacts::class)->handle(Flow::query()->sole(), [$this->contact->id]));
    expect(($this->in)(fn () => FlowRun::query()->sole()->status))->toBe('waiting');

    oaWaiting($this, 'Hola, sí me interesa');
    expect(($this->in)(fn () => FlowRun::query()->sole()->status))->toBe('completed')->and($this->sends)->toBe([]);
});

it('BAJA se cumple también en espera, sin mandar la confirmación (Meta no la dejaría salir)', function () {
    oaWaiting($this, 'BAJA');
    $consent = DB::table('contact_consents')->where('workspace_id', $this->ws->id)->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->value('status');
    expect($consent)->toBe('revoked')->and($this->sends)->toBe([])
        ->and(($this->in)(fn () => Message::query()->where('direction', 'out')->count()))->toBe(0);
});

it('lo que el negocio escribe desde la app de WhatsApp Business no es «otro asistente»', function () {
    $this->wa->mergeConfig(['coexistence' => true]);
    $this->wa->save();
    oaDirect($this, 'Hola');
    oaWebhook($this, 'smb_message_echoes', ['metadata' => ['display_phone_number' => '573000000000', 'phone_number_id' => '1111'], 'message_echoes' => [['from' => '573000000000',
        'to' => '573001234567', 'id' => 'wamid.CEL1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Hola, Ana']]]]);
    $detail = oaDetail($this);
    expect($detail['other_assistant'])->toBeNull()->and(collect($detail['messages'])->last()['author']['kind'])->toBe('phone')
        ->and(oaCard($this)['other_assistant'])->toBeNull()->and(oaAlerts($this))->toBe([])->and(oaMails('other_assistant'))->toBe(0);
});

it('un estado de un mensaje nuestro que llega en espera cuenta; el de uno que no es nuestro no deja nada', function () {
    oaDirect($this, 'Hola');
    $id = ($this->in)(fn () => Message::query()->findOrFail(oaService($this, 'ia')->messageId)->provider_message_id);
    oaStandby($this, ['statuses' => [
        ['id' => $id, 'status' => 'delivered', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '573001234567'],
        ['id' => 'wamid.AJENO', 'status' => 'delivered', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '573001234567'],
    ]]);
    expect(($this->in)(fn () => Message::query()->where('provider_message_id', $id)->value('status')))->toBe('delivered')
        ->and(($this->in)(fn () => Message::query()->where('provider_message_id', 'wamid.AJENO')->exists()))->toBeFalse()
        ->and(oaDetail($this)['other_assistant'])->toBeNull()->and(oaCard($this)['other_assistant'])->toBeNull();
});

it('un aviso raro o de otro número no rompe nada', function () {
    oaStandby($this, ['messages' => [['id' => '', 'type' => 'text']], 'message_echoes' => [['id' => 'x'], 'y', ['id' => 'wamid.Z', 'message' => 'no es un objeto']], 'statuses' => ['z']]);
    oaWebhook($this, 'standby', ['standby' => ['messages' => [oaText('Hola', 'wamid.Q1')]]]);
    oaWebhook($this, 'standby', ['metadata' => ['phone_number_id' => '9999'], 'standby' => ['messages' => [oaText('Hola', 'wamid.Q2')]]]);
    oaWebhook($this, 'messaging_handovers', ['recipient' => ['phone_number_id' => '1111'], 'type' => 'control_taken']);
    oaWebhook($this, 'messaging_handovers', ['sender' => ['phone_number' => '573001234567'], 'recipient' => ['phone_number_id' => '1111'], 'type' => 'control_nuevo']);
    expect(($this->in)(fn () => Message::query()->count()))->toBe(0)->and(oaCard($this)['other_assistant'])->toBeNull()
        ->and(($this->in)(fn () => ConversationEvent::query()->count()))->toBe(0);
});

it('«No avisarme más» apaga los avisos del número, pero la tarjeta lo sigue diciendo', function () {
    $url = "{$this->api}/channels/{$this->wa->publicId()}/other-assistant";
    $this->actingAs($this->owner)->postJson($url, ['quiet' => true])->assertStatus(422); // no pasa nada con este número
    oaWaiting($this, 'Hola');
    expect(oaAlerts($this))->toHaveCount(1);
    $this->actingAs($this->owner)->postJson($url, ['quiet' => true])->assertOk()->assertJsonPath('data.other_assistant.quiet', true);
    expect(oaAlerts($this))->toBe([])->and(oaCard($this)['other_assistant'])->toMatchArray(['level' => 'all', 'quiet' => true])
        ->and(DB::table('audit_logs')->where('action', 'channel.other_assistant_alerts')->count())->toBe(1);
    // Ni cuando vuelven ni cuando pasa otra vez a los pocos días.
    $this->travel(30)->hours();
    oaDirect($this, 'Hola', 'wamid.NEW1');
    $this->travel(10)->days();
    oaWaiting($this, 'Hola', 'wamid.SB7');
    expect(oaMails('other_assistant'))->toBe(1)->and(oaMails('other_assistant_ok'))->toBe(0)->and(oaAlerts($this))->toBe([]);
    // Si pasó un mes sin otro asistente, sí: ya es otra cosa.
    $this->travel(30)->hours();
    oaDirect($this, 'Hola', 'wamid.NEW2');
    $this->travel(40)->days();
    oaWaiting($this, 'Hola', 'wamid.SB8');
    expect(oaMails('other_assistant'))->toBe(2)->and(oaAlerts($this))->toHaveCount(1);

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->postJson($url, ['quiet' => true])->assertForbidden();
});

it('volver a conectar el número o desconectarlo borra el aviso', function () {
    oaWaiting($this, 'Hola');
    expect(oaCard($this)['other_assistant'])->not->toBeNull();
    $this->wa->refresh()->forceFill(['status' => 'disconnected'])->save();
    expect(OtherAssistant::present($this->wa->refresh()))->toBeNull()->and($this->wa->other_assistant)->toBeNull();
});
