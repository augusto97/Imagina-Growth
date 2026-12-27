<?php

declare(strict_types=1);

use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Email\Inbound\MailText;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\Feature\Messaging\Support\MailboxFixtures;

/*
 * Responder un correo (0.96.0, docs/diseno/correo-que-entra.md §4): sale por el correo del negocio, a la dirección desde la que esa persona
 * escribió y dentro del mismo hilo de su buzón. La dirección que recibe nunca envía.
 */

uses(MailboxFixtures::class);

beforeEach(function () {
    $this->setUpMailbox();
    $this->travelTo('2026-12-17 15:00:00');
    $this->arrives($this->mail('¿Cuánto cuesta pintar una sala?'));
    $this->chat = $this->mailChats()->sole();
});

/** Un envío que no hace una persona en la bandeja. */
function mailOut($test, array $more = []): DispatchResult
{
    return ($test->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(...$more + [
        'workspaceId' => $test->ws->id, 'contactId' => $test->chat->contact_id, 'channel' => Channel::Email, 'kind' => MessageKind::Service, 'sourceType' => 'inbox',
        'sourceId' => 'x', 'context' => ['text' => 'Hola', 'subject' => 'Hola'], 'channelAccountId' => $test->mailbox->id, 'idempotencyKey' => (string) Str::uuid(),
    ])));
}

it('la respuesta sale del correo del negocio, a quien escribió, y cae en el mismo hilo', function () {
    $this->answersMail($this->chat, "Desde \$350.000.\n¿Cuántos metros son?")->assertSuccessful();
    $sent = $this->lastSent();

    expect($sent->from?->email)->toBe('ventas@tienda.co')->and($sent->to[0]->email)->toBe('luisa@cliente.example')->and($sent->subject)->toBe('Re: Pintura para la sala')
        ->and($sent->replyTo[0]->email)->toBe('ventas@tienda.co')->and($sent->references)->toBe(['m1@cliente.example'])->and($sent->headers->ids('in-reply-to'))->toBe(['m1@cliente.example'])
        ->and(MailText::body($sent->text)->text)->toContain('Desde $350.000.')->not->toContain('¿Cuánto cuesta pintar una sala?')->and($sent->headers->has('list-unsubscribe'))->toBeFalse();

    $message = $this->mailMessages($this->chat->id)->last();
    // Queda con la cuenta que lo envió: así sus rebotes son los del correo del negocio.
    expect($message->direction)->toBe('out')->and($message->channel_account_id)->toBe($this->email->id)->and($message->status)->toBe('sent')->and($message->provider_message_id)->toBe('ses-1');

    // Y lo que ella contesta sobre eso vuelve al mismo chat, aunque su programa pierda el comienzo del hilo.
    $this->arrives($this->mail('Son 20 m²', subject: 'RE: otra cosa', also: $this->replies('ses-1@email.amazonses.com')));
    expect($this->mailChats())->toHaveCount(1)->and($this->mailMessages($this->chat->id))->toHaveCount(3)
        ->and($this->mailMessages($this->chat->id)->last()->payload['mail']['answers'])->toBe($message->id);
    $this->answersMail($this->chat->refresh(), 'Perfecto')->assertSuccessful();
    expect($this->lastSent()->references)->toBe(['ses-1@email.amazonses.com', 'm2@cliente.example']);
});

it('se le contesta a la dirección desde la que escribió, no a la de su ficha', function () {
    ($this->in)(fn () => DB::table('contact_identities')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'type' => 'email_hash', 'value' => BlindIndex::email($this->ws->id, 'ana@oficina.example'), 'first_seen_at' => now(), 'last_seen_at' => now()]));
    $email = $this->arrives($this->mail('Desde la oficina', from: 'Ana <ana@oficina.example>', subject: 'Mi pedido'));
    $chat = Conversation::withoutWorkspaceScope()->findOrFail($email->conversation_id);
    expect($chat->contact_id)->toBe($this->contact->id);

    $this->answersMail($chat, 'Ya va en camino')->assertSuccessful();
    expect($this->lastSent()->to[0]->email)->toBe('ana@oficina.example');
});

it('a quien llenó un formulario se le contesta sin meterlo en un hilo que no tiene', function () {
    $email = $this->arrives($this->mail('Quiero una cotización', from: 'Sitio web <wordpress@tienda.co>', subject: 'Nuevo mensaje de la web',
        also: fn (Email $m) => $m->replyTo('Pedro <pedro@cliente.example>')));
    $chat = Conversation::withoutWorkspaceScope()->findOrFail($email->conversation_id);
    $this->answersMail($chat, 'Con gusto')->assertSuccessful();

    expect($email->state)->toBe('chat')->and($this->lastSent()->to[0]->email)->toBe('pedro@cliente.example')->and($this->lastSent()->references)->toBe([]);
});

it('con un correo que no puede usar esa dirección, sale con la suya y pide que le contesten a la del negocio', function () {
    ($this->in)(fn () => $this->box->forceFill(['public_address' => 'ventas@otrodominio.example'])->save());
    $this->answersMail($this->chat, 'Con gusto')->assertSuccessful();

    expect($this->lastSent()->from?->email)->toBe('hola@tienda.co')->and($this->lastSent()->replyTo[0]->email)->toBe('ventas@otrodominio.example');
});

it('sin un correo para enviar, dice qué falta y no se pierde lo escrito', function () {
    $this->email->forceFill(['status' => 'disconnected'])->save();
    config(['igr-notices.mail.enabled' => false, 'mail.default' => 'log']);
    $answer = $this->answersMail($this->chat, 'Con gusto');

    expect($answer->status())->toBe(422)->and((string) $answer->json('message'))->toContain('conecta el correo de tu negocio')->and($this->sentCount())->toBe(0);
});

it('a quien se bloqueó o cuya dirección no sirve no se le manda nada', function () {
    DB::table('suppressions')->insert(['workspace_id' => $this->ws->id, 'channel' => 'email', 'value_bidx' => BlindIndex::email($this->ws->id, 'luisa@cliente.example'), 'reason' => 'complaint']);
    expect($this->answersMail($this->chat, 'Hola')->status())->toBe(422)->and($this->sentCount())->toBe(0);
});

it('por ahí no sale publicidad ni le escribe a quien no ha escrito', function () {
    expect(mailOut($this, ['kind' => MessageKind::Marketing, 'sourceType' => 'campaign'])->reason)->toBe('email_chat_service_only')
        ->and(mailOut($this, ['contactId' => $this->contact->id])->reason)->toBe('no_address')
        ->and($this->sentCount())->toBe(0);
});

it('una automatización le responde en el mismo hilo', function () {
    $result = mailOut($this, ['sourceType' => 'flow', 'conversationId' => $this->chat->id, 'context' => ['text' => 'Ya te contestamos', 'chat_id' => $this->chat->id]]);

    expect($result->reason)->toBeNull()->and($this->lastSent()->subject)->toBe('Re: Pintura para la sala')->and($this->mailMessages($this->chat->id)->last()->source_type)->toBe('flow');
});

it('con dos temas abiertos, cada respuesta va al suyo', function () {
    $this->arrives($this->mail('¿Hacen domicilios?', subject: 'Domicilio'));
    $this->answersMail($this->chat, 'Desde $350.000')->assertSuccessful();

    expect($this->lastSent()->subject)->toBe('Re: Pintura para la sala')->and($this->lastSent()->references)->toBe(['m1@cliente.example']);
});

it('al volver a enviar uno que falló, sigue en su hilo', function () {
    $this->answersMail($this->chat, 'Desde $350.000')->assertSuccessful();
    $message = $this->mailMessages($this->chat->id)->last();
    DB::table('messages')->where('id', $message->id)->update(['status' => 'failed', 'failed_reason' => 'timeout', 'provider_message_id' => null]);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/messages/{$message->publicId()}/retry", ['client_id' => (string) Str::uuid()])->assertSuccessful();

    expect($this->sentCount())->toBe(2)->and($this->lastSent()->references)->toBe(['m1@cliente.example'])->and($this->lastSent()->from?->email)->toBe('ventas@tienda.co');
});

it('ni la IA ni las respuestas automáticas contestan un correo por su cuenta', function () {
    ($this->in)(fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6]));
    Queue::fake([RunConversationAgent::class, SendAutoReply::class]);
    $this->arrives($this->mail('¿Siguen ahí?', also: $this->replies('m1@cliente.example')));

    Queue::assertNotPushed(RunConversationAgent::class);
    Queue::assertNotPushed(SendAutoReply::class);
});

it('los correos de siempre siguen saliendo: ninguno intenta irse por el buzón', function () {
    $sent = mailOut($this, ['contactId' => $this->contact->id, 'channelAccountId' => null, 'sourceType' => 'flow', 'kind' => MessageKind::Marketing, 'templateId' => 'tpl_email', 'context' => []]);
    expect($sent->reason)->toBeNull()->and($this->lastSent()->from?->email)->toBe('hola@tienda.co');

    // Sin correo propio, lo transaccional sale por el de la plataforma: el buzón no cuenta como uno.
    $this->email->forceFill(['status' => 'disconnected'])->save();
    expect(($this->in)(fn () => ChannelAccount::defaultFor(Channel::Email)))->toBeNull()
        ->and(($this->in)(fn () => ChannelAccount::query()->holdsChats()->pluck('id')->sort()->values()->all()))->toBe(collect([$this->wa->id, $this->mailbox->id])->sort()->values()->all());
});

it('un correo que se contesta con otra dirección del negocio usa la que tiene ese dominio', function () {
    $other = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'email', 'provider' => 'ses', 'display_name' => 'Otra marca', 'status' => 'active',
        'is_default' => false, 'external_id' => 'otramarca.co', 'identity' => 'otramarca.co', 'config' => ['domain' => 'otramarca.co', 'from_email' => 'hola@otramarca.co', 'from_name' => 'Otra marca']]));
    $box = ($this->in)(fn () => Mailboxes::create($this->ws, 'Otra marca', 'ventas@otramarca.co'));
    $email = $this->arrives($this->mail('¿Tienen tienda?', subject: 'Otra marca'), $box);
    $this->answersMail(Conversation::withoutWorkspaceScope()->findOrFail($email->conversation_id), 'Sí')->assertSuccessful();

    expect($this->lastSent()->from?->email)->toBe('ventas@otramarca.co')->and(Message::withoutWorkspaceScope()->orderByDesc('id')->first()?->channel_account_id)->toBe($other->id);
});
