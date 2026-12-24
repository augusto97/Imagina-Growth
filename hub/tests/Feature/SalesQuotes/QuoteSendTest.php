<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\SalesQuotes\Support\QuoteLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/QuotePanelFixtures.php';

/*
 * Mandarla y recordarla desde el panel (0.92.0, docs/diseno/venta-en-el-chat.md §2.2): antes se sabe por dónde sale, y queda mandada solo si el
 * mensaje de verdad salió.
 */

beforeEach(function () {
    sqtSetup($this);
    sqpReach($this, $this->ana);
});

function sqsUrl($test, string $quote): string
{
    return sqpIn($test, fn () => QuoteLink::url($test->ws, sqpQuote($test, $quote)));
}

it('sale por el chat abierto con su botón, toma su número y la persona queda en el embudo', function () {
    $chat = paidChat($this, $this->ana);
    $id = sqpMade($this)['id'];
    $route = sqpCall($this, 'GET', "{$id}/route")->assertOk()->json();
    expect($route['ways'])->toHaveCount(1)->and($route['missing'])->toBe([])->and($route['ways'][0])->toMatchArray(['via' => 'chat', 'channel' => 'whatsapp', 'key' => 'chat:'.$chat->publicId(), 'button' => true])
        ->and($route['ways'][0]['text'])->toBe('Hola, Ana. Te comparto la cotización de Pintar la casa por $1.200.000. Vale hasta el martes 19 de enero.');

    $made = sqpSend($this, $id)->assertCreated()->json();
    expect($made['via'])->toBe('chat')->and($made['quote'])->toMatchArray(['state' => 'sent', 'number' => 1, 'conversation_id' => $chat->publicId()])->and($made['quote']['url'])->toBe(sqsUrl($this, $id));
    $sent = $this->mailer->dispatched;
    expect($sent)->toHaveCount(1)->and([$sent[0]->channel->value, $sent[0]->kind->value, $sent[0]->channelAccountId])->toBe(['whatsapp', 'service', $chat->channel_account_id])
        ->and($sent[0]->context['text'])->toEndWith("Vale hasta el martes 19 de enero.\n".sqsUrl($this, $id))
        ->and($sent[0]->context['interactive'])->toMatchArray(['type' => 'cta_url', 'body' => ['text' => $route['ways'][0]['text']],
            'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => 'Ver la cotización', 'url' => sqsUrl($this, $id)]]])
        ->and(sqtHistory(sqpQuote($this, $id)))->toBe(['created', 'sent']);

    // Entra al embudo con quien la mandó a cargo, y su valor lo pone la aceptación, no el borrador.
    $lead = sqpLead($this);
    expect($lead)->not->toBeNull()->and($lead->origin)->toBe('whatsapp')->and($lead->owner_id)->toBe($this->owner->id)->and($lead->value_ws)->toBeNull()->and($lead->service)->toBe('Pintar la casa')
        ->and(sqpQuote($this, $id)->lead_id)->toBe($lead->id);
});

it('mandarla dos veces por una red lenta no repite nada', function () {
    paidChat($this, $this->ana);
    $id = sqpMade($this)['id'];
    $body = ['way' => sqpCall($this, 'GET', "{$id}/route")->json('ways.0.key'), 'client_id' => (string) Str::uuid()];
    $this->mailer->respondWith(function (OutboundMessage $m): DispatchResult {
        // Con el mensaje de verdad en la base, como lo deja quien envía.
        DB::table('messages')->insert(['id' => $id = strtoupper((string) Str::ulid()), 'workspace_id' => $m->workspaceId, 'contact_id' => $m->contactId, 'channel_account_id' => $m->channelAccountId, 'channel' => 'whatsapp',
            'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'queued', 'idempotency_key' => $m->idempotencyKey, 'payload' => encrypt('{}', false), 'created_at' => now(), 'updated_at' => now()]);

        return DispatchResult::queued($id);
    });
    sqpSend($this, $id, $body)->assertCreated();
    sqpSend($this, $id, $body)->assertOk()->assertJsonPath('quote.state', 'sent');

    expect($this->mailer->dispatched)->toHaveCount(1)->and(sqtHistory(sqpQuote($this, $id)))->toBe(['created', 'sent']);
});

it('si el mensaje no sale, no queda mandada y dice por qué', function () {
    paidChat($this, $this->ana);
    $id = sqpMade($this)['id'];
    $this->mailer->respondWith(fn () => DispatchResult::denied('channel_unavailable'));
    sqpSend($this, $id)->assertStatus(422)->assertJsonPath('reason', 'not_sent')->assertJsonPath('message', 'Este número está en pausa o desconectado, y por eso no sale nada. Revísalo en Conexiones.');
    expect(sqpQuote($this, $id))->status->toBe('draft')->number->toBeNull()->and(sqpLead($this))->toBeNull('no se mandó: no hay nada que seguir');

    // Lo que le falta se dice antes de intentar mandarla.
    $blank = sqpMade($this, ['lines' => [['name' => 'Pintura por metro', 'quantity' => '20', 'price' => null]]])['id'];
    sqpSend($this, $blank)->assertStatus(422)->assertJsonPath('reason', 'missing_price');
    expect($this->mailer->dispatched)->toBe([]);
});

it('con el chat cerrado va con la plantilla que Meta aprobó; sin ella, por correo; y si no hay por dónde, dice qué falta', function () {
    $chat = paidChat($this, $this->ana);
    $mail = sqpMail($this);
    $id = sqpMade($this)['id'];
    expect(sqpWays($this, $id))->toBe([['chat', 'email'], []]);

    $this->travelTo(now()->addHours(25));
    expect(sqpWays($this, $id))->toBe([['email'], ['template']]);
    sqpTemplate($this, 'PENDING');
    expect(sqpCall($this, 'GET', "{$id}/route")->json())->toMatchArray(['missing' => [['what' => 'template']]])->and(sqpCall($this, 'GET', "{$id}/route")->json('template.status'))->toBe('pending');
    DB::table('wa_templates')->update(['status' => 'APPROVED']);
    $route = sqpCall($this, 'GET', "{$id}/route")->json();
    expect(array_column($route['ways'], 'via'))->toBe(['template', 'email'])->and($route['ways'][0])->toMatchArray(['text' => 'Hola, Ana. Tu cotización de Pintar la casa por $ 1.200.000 está lista.', 'editable' => false, 'button' => true]);

    sqpSend($this, $id)->assertCreated()->assertJsonPath('via', 'template');
    $wa = $this->mailer->dispatched[0];
    expect([$wa->kind->value, $wa->channelAccountId, $wa->context['cotizacion']['enlace']])->toBe(['utility', $chat->channel_account_id, sqsUrl($this, $id)])
        ->and(sqpIn($this, fn () => Conversation::query()->count()))->toBe(1, 'en el chat que ya tenía');

    // Sin nada conectado que sirva: se puede copiar el enlace.
    DB::table('wa_templates')->update(['status' => 'REJECTED']);
    sqpIn($this, fn () => $mail->delete());
    config(['mail.default' => 'log']);
    $other = sqpMade($this)['id'];
    expect(sqpWays($this, $other))->toBe([[], ['template', 'email_account']]);
    $nobody = sqpIn($this, fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Luz']));
    expect(sqpWays($this, sqpMade($this, contact: $nobody)['id']))->toBe([[], ['address']]);
});

it('a quien no tiene chat le abre uno: con un número no oficial va el texto y con uno oficial, la plantilla', function () {
    sqpMail($this);
    sqpIn($this, fn () => paidChat($this, bookingContact($this->ws, ['first_name' => 'Otra', 'email' => null, 'phone' => '+573009990000'])));
    $id = sqpMade($this)['id'];
    expect(sqpWays($this, $id))->toBe([['email'], ['template']]);
    sqpTemplate($this);
    sqpSend($this, $id)->assertCreated()->assertJsonPath('via', 'template');
    $chat = sqpIn($this, fn () => Conversation::query()->where('contact_id', $this->ana->id)->sole());
    expect(sqpQuote($this, $id)->conversation_id)->toBe($chat->id)->and($chat->assignee_id)->toBe($this->owner->id);

    sqpIn($this, fn () => ChannelAccount::query()->where('channel', 'whatsapp')->sole()->forceFill(['provider' => 'imagina_whats'])->save());
    $luz = sqpReach($this, bookingContact($this->ws, ['first_name' => 'Luz', 'email' => null, 'phone' => '+573001112222']));
    $second = sqpMade($this, contact: $luz)['id'];
    $route = sqpCall($this, 'GET', "{$second}/route")->json('ways.0');
    expect($route)->toMatchArray(['via' => 'whatsapp', 'button' => false]);
    sqpSend($this, $second)->assertCreated();
    $text = end($this->mailer->dispatched);
    expect($text->context['text'])->toStartWith('Hola, Luz. Te comparto')->toEndWith(sqsUrl($this, $second))->and($text->kind->value)->toBe('service');
});

it('si la atiende otra persona del equipo no se le escribe por ahí, y lo dice', function () {
    sqpMail($this);
    $chat = paidChat($this, $this->ana);
    [$agent, $other] = [sqpAgent($this), sqpAgent($this)];
    sqpAssign($this, $chat, $agent);
    $id = sqpMade($this, as: $agent)['id'];
    expect(sqpWays($this, $id, as: $agent))->toBe([['chat', 'email'], []]);
    sqpAssign($this, $chat, $other);
    expect(sqpWays($this, $id, as: $agent))->toBe([['email'], ['taken']]);

    // Lo que se eligió ya no se puede: no sale por otro lado sin avisar.
    sqpSend($this, $id, ['way' => 'chat:'.$chat->publicId()], as: $agent)->assertStatus(409)->assertJsonPath('reason', 'way')->assertJsonPath('route.ways.0.via', 'email');
    expect($this->mailer->dispatched)->toBe([]);
});

it('por correo va con el nombre del negocio, lo que se escribió y un botón', function () {
    sqpMail($this);
    $id = sqpMade($this)['id'];
    expect(sqpCall($this, 'GET', "{$id}/route")->json('ways.0'))->toMatchArray(['via' => 'email', 'key' => 'email', 'to' => 'ana@example.com']);
    sqpSend($this, $id, ['text' => "Hola, Ana.\nTe la mando con <b>todo</b> incluido."])->assertCreated()->assertJsonPath('via', 'email');

    $mail = $this->mailer->dispatched[0];
    expect([$mail->channel->value, $mail->kind->value, $mail->context['subject']])->toBe(['email', 'transactional', 'Tu cotización: Pintar la casa'])
        ->and($mail->context['html'])->toContain('Te la mando con &lt;b&gt;todo&lt;/b&gt; incluido.')->toContain('Ver la cotización')->toContain(sqsUrl($this, $id))->toContain('$1.200.000')
        ->and($mail->context['text'])->toContain(sqsUrl($this, $id))
        ->and(sqpLead($this)->origin)->toBe('quote');
});

it('en el chat de la web de quien ya se fue, primero va por otro lado', function () {
    sqpMail($this);
    $web = sqpIn($this, fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'status' => 'active', 'is_default' => true, 'external_id' => 'web-1']));
    $chat = sqpIn($this, fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $web->id, 'contact_id' => $this->ana->id, 'status' => 'open', 'ai_mode' => 'auto', 'last_message_at' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]));
    $id = sqpMade($this)['id'];
    expect(sqpWays($this, $id)[0])->toBe(['email', 'chat']);
    WebChatPresence::seen($this->ws->id, $chat->id, 'https://tienda.test/', 'Inicio');
    expect(sqpWays($this, $id)[0])->toBe(['chat', 'email'])->and(sqpCall($this, 'GET', "{$id}/route")->json('ways.0.button'))->toBeFalse();
});

it('a quien bloqueó al negocio no se le insiste', function () {
    paidChat($this, $this->ana);
    $id = sqpMade($this)['id'];
    sqpIn($this, function () {
        Suppression::add($this->ws->id, 'whatsapp', $this->ana->phone_bidx, 'wa_block');
    });
    sqpMail($this);
    expect(sqpWays($this, $id))->toBe([['email'], ['blocked']]);
});

it('«Recordársela» lleva el mensaje escrito según si ya la abrió, y solo sirve mientras se espera la respuesta', function () {
    paidChat($this, $this->ana);
    $id = sqpMade($this)['id'];
    sqpCall($this, 'GET', "{$id}/route?for=remind")->assertStatus(422)->assertJsonPath('reason', 'draft');
    sqpSend($this, $id)->assertCreated();
    expect(sqpCall($this, 'GET', "{$id}/route?for=remind")->json('ways.0.text'))->toBe('Hola, Ana. ¿Pudiste ver la cotización de Pintar la casa por $1.200.000? Vale hasta el martes 19 de enero.');

    sqtDo($this, fn ($desk) => $desk->opened(sqpQuote($this, $id)));
    $this->travelTo('2027-01-18 15:00');
    expect(sqpCall($this, 'GET', "{$id}/route?for=remind")->json('missing.0.what'))->toBe('template');
    sqpIn($this, fn () => Conversation::query()->update(['last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]));
    expect(sqpCall($this, 'GET', "{$id}/route?for=remind")->json('ways.0.text'))->toBe('Hola, Ana. ¿Qué te pareció la cotización de Pintar la casa por $1.200.000? Vence mañana. Si tienes alguna duda, dime y la resolvemos.');
    sqpSend($this, $id, ['text' => 'Ana, ¿seguimos?'], 'remind')->assertCreated();
    expect(end($this->mailer->dispatched)->context['text'])->toBe("Ana, ¿seguimos?\n".sqsUrl($this, $id))->and(sqpQuote($this, $id)->reminded_at)->not->toBeNull()
        ->and(sqtHistory(sqpQuote($this, $id)))->toBe(['created', 'sent', 'viewed', 'reminded']);

    $this->travelTo('2027-01-21 15:00');
    sqpSend($this, $id, ['way' => 'email'], 'remind')->assertStatus(422)->assertJsonPath('reason', 'expired');
});

it('copiar el enlace la deja mandada la primera vez, para que siempre abra', function () {
    $id = sqpMade($this)['id'];
    $made = sqpCall($this, 'POST', "{$id}/link")->assertOk()->json();
    expect($made['url'])->toBe(sqsUrl($this, $id))->and($made['quote'])->toMatchArray(['state' => 'sent', 'number' => 1])->and($this->mailer->dispatched)->toBe([]);
    sqpCall($this, 'POST', "{$id}/link")->assertOk()->assertJsonPath('url', $made['url']);
    expect(sqtHistory(sqpQuote($this, $id)))->toBe(['created', 'sent'], 'copiarlo otra vez no es mandarla otra vez')->and(sqpLead($this)?->origin)->toBe('quote');

    $retired = sqpMade($this)['id'];
    sqpCall($this, 'POST', "{$retired}/link")->assertOk();
    sqpCall($this, 'POST', "{$retired}/cancel")->assertOk();
    sqpCall($this, 'POST', "{$retired}/link")->assertStatus(422)->assertJsonPath('reason', 'cancelled');
});

it('una que ya tiene lead no crea otro, y la de un negocio sin embudo se manda igual', function () {
    paidChat($this, $this->ana);
    $first = sqpMade($this)['id'];
    sqpSend($this, $first)->assertCreated();
    $lead = sqpLead($this);
    $second = sqpMade($this, ['title' => 'Otra cosa'])['id'];
    sqpSend($this, $second)->assertCreated();
    expect(sqpQuote($this, $second)->lead_id)->toBe($lead->id)->and(sqpLead($this)->id)->toBe($lead->id)->and($lead->refresh()->service)->toBe('Pintar la casa');
});
