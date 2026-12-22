<?php

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * 0.77.0 (modulos.md M10): con varios números de WhatsApp se elige desde cuál sale una campaña. En automático, el del
 * último chat con la persona si allá está aprobada la plantilla; si no, el principal; nunca uno donde no lo está.
 */

uses(CampaignFixtures::class);

beforeEach(function () {
    $this->campaignWorkspace();
    $this->travelTo(CarbonImmutable::parse('2026-11-24 10:00:00', 'America/Bogota')); // martes
    Queue::fake([SendMessageJob::class, DeliverTeamNotice::class]);
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    $this->main = $this->inWs(fn () => tap(ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail())
        ->update(['display_name' => 'Ventas', 'external_id' => '1111', 'config' => ['waba_id' => 'waba-1', 'phone_number_id' => '1111', 'access_token' => 'EAAB-uno']]));
    $this->ana = realContact($this, 'Ana', '+573001234567');
});

/** Un contacto con un celular que de verdad existe en Colombia (aquí el mensaje pasa por el despachador real). */
function realContact(object $test, string $name, string $phone): Contact
{
    return $test->contact($name, attrs: ['phone' => $phone, 'phone_bidx' => BlindIndex::phone($test->ws->id, $phone)]);
}

/** Otro número de WhatsApp oficial del negocio, en la cuenta de Meta que se diga. */
function secondNumber(object $test, string $waba = 'waba-2', array $attrs = []): ChannelAccount
{
    return $test->inWs(fn () => ChannelAccount::query()->create($attrs + ['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'Soporte', 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => false, 'external_id' => '3333', 'identity' => '+57 301 0000000',
        'config' => ['waba_id' => $waba, 'phone_number_id' => '3333', 'access_token' => 'EAAB-dos']]));
}

/** Una plantilla aprobada en ese número; devuelve su ID público. */
function templateOf(object $test, ChannelAccount $account, string $body = 'Hola {{1}}, hay ofertas', string $status = 'APPROVED'): string
{
    $tpl = $test->template('whatsapp', 'Oferta', null, $status);
    DB::table('templates')->where('id', substr($tpl, 4))->update(['body_text' => null, 'variables' => json_encode(['body' => ['1' => '{{ contacto.nombre }}']])]);
    DB::table('wa_templates')->where('id', waRow($tpl))->update(['channel_account_id' => $account->id, 'name' => 'igr_oferta', 'components' => json_encode([['type' => 'BODY', 'text' => $body, 'example' => ['body_text' => [['Ana']]]]])]);

    return $tpl;
}

function waRow(string $tpl): string
{
    return (string) DB::table('templates')->where('id', substr($tpl, 4))->value('wa_template_id');
}

/** La misma plantilla de Meta, ahora en la cuenta de otro número. */
function twinOf(object $test, string $tpl, ChannelAccount $account, string $status = 'APPROVED', ?string $body = null): string
{
    $row = (array) DB::table('wa_templates')->where('id', waRow($tpl))->first();
    $id = strtoupper((string) Str::ulid());
    DB::table('wa_templates')->insert(array_merge($row, ['id' => $id, 'channel_account_id' => $account->id, 'name' => 'igr_oferta_2', 'status' => $status,
        'components' => json_encode([['text' => $body ?? 'Hola {{1}}, hay ofertas', 'type' => 'body']])]));

    return $id;
}

function chatOn(object $test, ChannelAccount $account, Contact $contact, string $at = '-1 day'): Conversation
{
    return $test->inWs(fn () => Conversation::query()->create(['workspace_id' => $test->ws->id, 'channel_account_id' => $account->id, 'contact_id' => $contact->id,
        'status' => 'open', 'last_inbound_at' => now()->modify($at), 'last_message_at' => now()->modify($at)]));
}

function sendTo(object $test, string $tpl, ?ChannelAccount $chosen = null, MessageKind $kind = MessageKind::Marketing): DispatchResult
{
    return $test->inWs(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(workspaceId: $test->ws->id, contactId: $test->ana->id, channel: Channel::WhatsApp, kind: $kind,
        sourceType: 'flow', templateId: substr($tpl, 4), idempotencyKey: (string) Str::uuid(), channelAccountId: $chosen?->id)));
}

function numberOf(object $test, DispatchResult $result): ?string
{
    return $test->inWs(fn () => Message::query()->find($result->messageId)?->channel_account_id);
}

it('sale por el número del último chat con esa persona, con la versión de la plantilla de esa cuenta', function () {
    $second = secondNumber($this);
    $tpl = templateOf($this, $this->main);
    twinOf($this, $tpl, $second);
    chatOn($this, $this->main, $this->ana, '-5 days');
    chatOn($this, $second, $this->ana, '-1 day');

    $result = sendTo($this, $tpl);

    expect($result->status)->toBe(DispatchResult::QUEUED)->and(numberOf($this, $result))->toBe($second->id);
    expect($this->inWs(fn () => Message::query()->findOrFail($result->messageId)->payload['wa']['name']))->toBe('igr_oferta_2');
});

it('si en el número del último chat no está aprobada, sale por el principal', function (?string $status, ?string $body) {
    $second = secondNumber($this);
    $tpl = templateOf($this, $this->main);
    if ($status !== null) {
        twinOf($this, $tpl, $second, $status, $body); // allá está en revisión, o es otra con otro texto
    }
    chatOn($this, $second, $this->ana);

    $result = sendTo($this, $tpl);

    expect($result->status)->toBe(DispatchResult::QUEUED)->and(numberOf($this, $result))->toBe($this->main->id);
})->with(['no existe allá' => [null, null], 'en revisión' => ['PENDING', null], 'otro texto' => ['APPROVED', 'Hola {{1}}, otra cosa']]);

it('nunca sale por una cuenta de Meta donde la plantilla no existe', function () {
    $second = secondNumber($this);
    $tpl = templateOf($this, $second);

    // Principal sin la plantilla: sale por el otro, donde sí está aprobada.
    expect(numberOf($this, sendTo($this, $tpl)))->toBe($second->id);

    // Con el principal elegido a mano no hay reemplazo: no sale y dice por qué.
    $denied = sendTo($this, $tpl, $this->main);
    expect($denied->status)->toBe(DispatchResult::DENIED)->and($denied->reason)->toBe(PolicyDecision::TEMPLATE_OTHER_NUMBER);

    // Y si el número que la tenía ya no está conectado, tampoco: antes Meta rechazaba cada envío.
    $this->inWs(fn () => $second->update(['status' => 'disconnected']));
    expect(sendTo($this, $tpl)->reason)->toBe(PolicyDecision::TEMPLATE_OTHER_NUMBER);
});

it('dos números de la misma cuenta de Meta comparten la plantilla', function () {
    $second = secondNumber($this, 'waba-1');
    $tpl = templateOf($this, $this->main);
    chatOn($this, $second, $this->ana);

    expect(numberOf($this, sendTo($this, $tpl)))->toBe($second->id)
        ->and($this->inWs(fn () => WhatsAppApproval::issue($this->ws->id, $tpl, $second->publicId())))->toBeNull();
});

it('un número con la calidad baja no se usa para marketing aunque sea el del último chat', function () {
    $second = secondNumber($this, 'waba-1', ['quality_rating' => 'RED']);
    $tpl = templateOf($this, $this->main);
    chatOn($this, $second, $this->ana);

    expect(numberOf($this, sendTo($this, $tpl)))->toBe($this->main->id)
        ->and(numberOf($this, sendTo($this, $tpl, null, MessageKind::Utility)))->toBe($second->id);
});

it('un número con problemas o que Meta no deja iniciar chats tampoco se usa por el último chat; lo del principal no se cambia de número', function (array $state) {
    $second = secondNumber($this);
    $tpl = templateOf($this, $this->main);
    twinOf($this, $tpl, $second);
    chatOn($this, $second, $this->ana);
    $pick = fn () => $this->inWs(fn () => (new WhatsAppSender($this->ws->id))->pick($this->ana->id, substr($tpl, 4), true)?->id);
    expect($pick())->toBe($second->id);
    $second->forceFill($state)->save();
    expect($pick())->toBe($this->main->id);

    $this->inWs(fn () => Conversation::query()->delete());
    $second->forceFill(['problem' => null, 'restriction' => null])->save();
    $this->main->forceFill($state)->save();
    expect($pick())->toBe($this->main->id);
})->with([
    'con problemas' => [['problem' => 'token']],
    'restringido por Meta' => [['restriction' => ['blocks' => ['start' => null]]]],
]);

it('el asistente ofrece los números y guarda el elegido; con otro canal se borra', function () {
    $campaign = $this->readyCampaign([$this->segmentOf('VIP', [$this->ana])], ['template_id' => templateOf($this, $this->main)]);
    $path = $this->api('/'.$campaign->publicId());
    expect($this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->json('whatsapp_numbers'))->toHaveCount(1);

    $second = secondNumber($this);
    $numbers = $this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->json('whatsapp_numbers');
    expect(array_column($numbers, 'name'))->toBe(['Ventas', 'Soporte'])->and($numbers[0]['is_default'])->toBeTrue();

    $this->actingAs($this->owner)->patchJson($path, ['channel_account_id' => $second->publicId()])->assertOk()->assertJsonPath('channel_account_id', $second->publicId());
    expect($campaign->refresh()->channel_account_id)->toBe($second->id);
    $copy = $this->actingAs($this->owner)->postJson($path.'/duplicate')->assertCreated();
    expect($copy->json('channel_account_id'))->toBe($second->publicId());

    // Ni el correo ni un número de otro negocio o que ya no está.
    $email = $this->inWs(fn () => ChannelAccount::query()->where('channel', 'email')->firstOrFail());
    foreach ([$email->publicId(), 'cha_'.strtoupper((string) Str::ulid())] as $bad) {
        $this->actingAs($this->owner)->patchJson($path, ['channel_account_id' => $bad])->assertUnprocessable()->assertJsonValidationErrors(['channel_account_id']);
    }
    $this->actingAs($this->owner)->patchJson($path, ['channel' => 'email'])->assertOk()->assertJsonPath('channel_account_id', null);
});

it('la revisión exige que esté aprobada en el número elegido y dice qué hacer; después sale por él', function () {
    $second = secondNumber($this);
    $tpl = templateOf($this, $this->main);
    chatOn($this, $this->main, $this->ana);
    $campaign = $this->readyCampaign([$this->segmentOf('VIP', [$this->ana])], ['template_id' => $tpl, 'channel_account_id' => $second->publicId()]);
    $path = $this->api('/'.$campaign->publicId());

    $issue = $this->actingAs($this->owner)->postJson($path.'/review')->assertOk()->json('compliance.template_issues.0');
    expect($issue['code'])->toBe(WhatsAppApproval::OTHER_NUMBER)
        ->and($issue['message'])->toContain('aprobada en «Ventas», no en «Soporte»');
    $this->actingAs($this->owner)->postJson($path.'/schedule')->assertUnprocessable()->assertJsonValidationErrors(['template_id']);

    // Se manda a revisión con ese número: la de «Ventas» queda como estaba.
    Http::fake(['graph.test/*' => Http::response(['id' => '998877', 'status' => 'PENDING'])]);
    $own = $this->inWs(fn () => $campaign->refresh()->template_id);
    $linked = DB::table('templates')->where('id', $own)->value('wa_template_id');
    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/templates/tpl_{$own}/whatsapp/submit", ['account' => $second->publicId()])->assertOk();
    expect($res->json('whatsapp_submission.status'))->toBe('submitted')
        ->and(DB::table('templates')->where('id', $own)->value('wa_template_id'))->toBe($linked)
        ->and(DB::table('wa_templates')->where('id', $linked)->value('status'))->toBe('APPROVED');
    Http::assertSent(fn ($r) => str_contains($r->url(), 'waba-2/message_templates') && $r->hasHeader('Authorization', 'Bearer EAAB-dos'));
    expect($this->actingAs($this->owner)->postJson($path.'/review')->assertOk()->json('compliance.template_issues.0.code'))->toBe(WhatsAppApproval::PENDING);
    // Otra vez no la repite.
    expect($this->inWs(fn () => app(SubmitWhatsAppTemplate::class)->handle($this->ws, Template::query()->findOrFail($own), $second->publicId())['status']))->toBe('unchanged');

    $this->inWs(fn () => WaTemplate::query()->where('channel_account_id', $second->id)->firstOrFail()->forceFill(['status' => 'APPROVED'])->save());
    $this->actingAs($this->owner)->postJson($path.'/schedule')->assertOk();
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    expect($this->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->pluck('channel_account_id')->all()))->toBe([$second->id]);
});

it('si el número elegido se desconecta, la revisión pide elegir otro', function () {
    $second = secondNumber($this);
    $tpl = templateOf($this, $second);
    $campaign = $this->readyCampaign([$this->segmentOf('VIP', [$this->ana])], ['template_id' => $tpl, 'channel_account_id' => $second->publicId()]);
    $this->inWs(fn () => $second->update(['status' => 'disconnected']));

    $issue = $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/review'))->assertOk()->json('compliance.template_issues.0');
    expect($issue['code'])->toBe(WhatsAppApproval::NUMBER_GONE)->and($issue['message'])->toContain('ya no está conectado');
});

it('una campaña sin número elegido reparte a cada persona por su número, también en la revisión', function () {
    $second = secondNumber($this, 'waba-1');
    $luis = realContact($this, 'Luis', '+573001234568');
    chatOn($this, $second, $luis);
    $tpl = templateOf($this, $this->main);
    $campaign = $this->readyCampaign([$this->segmentOf('VIP', [$this->ana, $luis])], ['template_id' => $tpl]);
    expect($campaign->channel_account_id)->toBeNull();

    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/schedule'))->assertOk();
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    $sent = $this->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->pluck('channel_account_id', 'contact_id')->all());
    expect($sent)->toEqual([$this->ana->id => $this->main->id, $luis->id => $second->id]);

    // La calidad que frena es la del número que escribe: con el principal en rojo, a Luis sí le llega.
    $this->inWs(fn () => $this->main->update(['quality_rating' => 'RED']));
    $other = $this->readyCampaign([$this->segmentOf('VIP 2', [$this->ana, $luis])], ['template_id' => $tpl]);
    $this->inWs(fn () => DB::table('messages')->delete());
    $excluded = $this->actingAs($this->owner)->postJson($this->api('/'.$other->publicId().'/review'))->assertOk()->json('compliance.excluded');
    expect(collect($excluded)->firstWhere('reason', PolicyDecision::QUALITY_LOW)['count'] ?? null)->toBe(1);
});
