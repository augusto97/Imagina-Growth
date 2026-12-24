<?php

use App\Domain\Inbox\Actions\ScheduledMessages;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Models\ScheduledInboxMessage;
use App\Domain\Inbox\Support\LaterTimes;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Recuérdame» y «Enviar más tarde» (0.32.0, revisión de módulos C7, modulos.md M11): el recordatorio es de quien lo
 * pide (sube el chat y le avisa a su hora; se cancela si el cliente escribe antes, cuando así se eligió); el mensaje
 * programado sale solo a su hora por `SendInboxMessage` (la política y el despachador deciden al enviarlo, no antes),
 * respeta la ventana de 24 h, nunca sale dos veces y entra en exportar y borrar los datos del contacto.
 */
beforeEach(function () {
    $this->setUpMessaging();
    // Jueves 10 de diciembre de 2026, 10:00 en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    Http::fake(['graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]])]);
    ilInbound($this, 'wamid.L1', 'Hola, ¿me confirmas mañana?');
    $this->chat = ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->latest('created_at')->firstOrFail());
    $this->url = "{$this->api}/conversations/{$this->chat->publicId()}";
});

function ilInbound($test, string $id, string $text)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['id' => $id, 'type' => 'text', 'text' => ['body' => $text], 'from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

/** @return list<Message> */
function ilOutbound($test): array
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Message::query()->where('conversation_id', $test->chat->id)->where('direction', 'out')->orderBy('id')->get()->all());
}

it('da las horas sugeridas en la hora del negocio y lo pendiente del chat', function () {
    $r = $this->actingAs($this->owner)->getJson("{$this->url}/later")->assertOk();

    expect(collect($r->json('data.presets'))->pluck('local', 'key')->all())->toBe([
        'in_1h' => '2026-12-10T11:00', 'this_afternoon' => '2026-12-10T15:00', 'tomorrow_9' => '2026-12-11T09:00', 'monday_9' => '2026-12-14T09:00',
    ])
        ->and($r->json('data.window.state'))->toBe('open')
        ->and($r->json('data.window.templates'))->toBeTrue()
        ->and($r->json('data.reminders'))->toBe([])
        ->and($r->json('data.scheduled'))->toBe([]);
});

it('«Esta tarde» es a las 3, a las 5 si ya casi son y desde las 4 no se ofrece', function (string $now, ?string $local) {
    $this->travelTo(CarbonImmutable::parse($now, 'America/Bogota'));
    $presets = collect($this->actingAs($this->owner)->getJson("{$this->url}/later")->assertOk()->json('data.presets'))->pluck('local', 'key');
    expect($presets->get('this_afternoon'))->toBe($local);
    $asked = $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['preset' => 'this_afternoon']);
    if ($local === null) {
        $asked->assertUnprocessable()->assertJsonPath('message', 'Esa hora ya pasó: elige una más adelante.');
        // El atajo guardado en una respuesta rápida no se queda sin hora: pasa a la mañana siguiente.
        expect(LaterTimes::local($this->ws, LaterTimes::soon($this->ws, 'this_afternoon')))->toBe('2026-12-11T09:00');
    } else {
        $asked->assertCreated()->assertJsonPath('data.local', $local);
    }
})->with([
    ['2026-12-10 07:30', '2026-12-10T15:00'],
    ['2026-12-10 13:59', '2026-12-10T15:00'],
    ['2026-12-10 14:00', '2026-12-10T17:00'],
    ['2026-12-10 15:59', '2026-12-10T17:00'],
    ['2026-12-10 16:00', null],
    ['2026-12-10 21:00', null],
]);

it('«Recuérdame»: a la hora sube el chat y le avisa solo a quien lo pidió, una vez', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $created = $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['preset' => 'in_1h', 'note' => 'Llamar por la cotización'])->assertCreated();
    expect($created->json('data.local'))->toBe('2026-12-10T11:00')
        ->and($created->json('data.note'))->toBe('Llamar por la cotización');

    // Solo lo ve quien lo pidió, y la nota va cifrada.
    expect($this->actingAs($admin)->getJson("{$this->url}/later")->json('data.reminders'))->toBe([])
        ->and($this->actingAs($this->owner)->getJson("{$this->url}/later")->json('data.reminders'))->toHaveCount(1)
        ->and(DB::table('inbox_reminders')->value('note'))->not->toContain('cotización');

    // Antes de la hora no pasa nada.
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(($this->in)(fn () => InboxReminder::query()->sole()->status))->toBe('pending');

    $this->travel(61)->minutes();
    $before = ($this->in)(fn () => $this->chat->fresh()->last_message_at);
    $this->artisan('igr:inbox:later')->assertSuccessful();
    $this->artisan('igr:inbox:later')->assertSuccessful();

    ($this->in)(function () use ($before) {
        expect(InboxReminder::query()->sole()->status)->toBe('done')
            ->and($this->chat->fresh()->last_message_at->greaterThan($before))->toBeTrue()
            ->and(ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'reminder')->count())->toBe(1);
    });
    $notices = DB::table('notices')->where('kind', 'conversation.reminder')->get();
    expect($notices)->toHaveCount(1)
        ->and($notices->first()->user_id)->toBe($this->owner->id);
});

it('«Recuérdame» se cancela si el cliente escribe antes, cuando así se eligió', function () {
    $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['preset' => 'tomorrow_9', 'cancel_on_reply' => true])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['at' => '2026-12-11T09:30'])->assertCreated();

    ilInbound($this, 'wamid.L2', 'Ya lo revisé, gracias');

    ($this->in)(function () {
        $rows = InboxReminder::query()->orderBy('remind_at')->get();
        expect($rows[0]->status)->toBe('cancelled')
            ->and($rows[0]->cancel_reason)->toBe('replied')
            ->and($rows[1]->status)->toBe('pending');
    });
});

it('«Recuérdame» rechaza horas pasadas, lejanas y más de tres por persona, y se cancela a mano', function () {
    $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['at' => '2026-12-10T09:00'])->assertStatus(422)->assertJsonPath('reason', 'when');
    $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['at' => '2027-03-01T09:00'])->assertStatus(422)->assertJsonPath('reason', 'when');
    $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['preset' => 'next_year'])->assertStatus(422);

    $ids = [];
    foreach (['in_1h', 'tomorrow_9', 'monday_9'] as $preset) {
        $ids[] = $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['preset' => $preset])->assertCreated()->json('data.id');
    }
    $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['preset' => 'in_1h'])->assertStatus(422)->assertJsonPath('reason', 'limit');

    $this->actingAs($this->owner)->deleteJson("{$this->url}/reminders/{$ids[0]}")->assertOk();
    $this->actingAs($this->owner)->deleteJson("{$this->url}/reminders/{$ids[0]}")->assertStatus(409);
    // El de otra persona no existe para quien no lo pidió.
    $agent = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $this->actingAs($agent)->deleteJson("{$this->url}/reminders/{$ids[1]}")->assertNotFound();
});

it('«Enviar más tarde»: sale solo a su hora por el despachador, con su autor y una sola vez', function () {
    $r = $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'text', 'text' => 'Hola Ana, ¿pudiste revisar la cotización?', 'at' => '2026-12-10T15:00'])
        ->assertCreated();
    expect($r->json('data.local'))->toBe('2026-12-10T15:00')
        ->and($r->json('data.message'))->toContain('a las 3:00');

    // Nada sale antes de la hora y el texto va cifrado.
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(ilOutbound($this))->toBe([])
        ->and(DB::table('inbox_scheduled_messages')->value('payload'))->not->toContain('cotización');
    $listed = $this->actingAs($this->owner)->getJson("{$this->url}/later")->json('data.scheduled');
    expect($listed)->toHaveCount(1)
        ->and($listed[0]['text'])->toBe('Hola Ana, ¿pudiste revisar la cotización?')
        ->and($listed[0]['mine'])->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:00:30', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();
    $this->artisan('igr:inbox:later')->assertSuccessful();

    $out = ilOutbound($this);
    expect($out)->toHaveCount(1)
        ->and($out[0]->idempotency_key)->toStartWith('inbox:'.$this->chat->id.':sched-')
        ->and($out[0]->payload['text'] ?? null)->toBe('Hola Ana, ¿pudiste revisar la cotización?');
    ($this->in)(function () use ($out) {
        $s = ScheduledInboxMessage::query()->sole();
        expect($s->status)->toBe('sent')
            ->and($s->message_id)->toBe($out[0]->id)
            ->and(ConversationEvent::query()->where('kind', 'scheduled')->count())->toBe(1);
    });
    expect(AuditLog::query()->where('action', 'inbox.message_scheduled')->count())->toBe(1);
    expect(collect(Http::recorded())->filter(fn (array $r) => str_contains($r[0]->body(), 'pudiste revisar'))->count())->toBe(1);
});

it('«Enviar más tarde» no deja programar un texto para cuando la ventana de 24 h ya cerró y ofrece una plantilla', function () {
    // La ventana cierra mañana a las 10:00 (24 h después del mensaje del cliente).
    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'text', 'text' => 'Hola', 'preset' => 'monday_9'])
        ->assertStatus(422)->assertJsonPath('reason', 'window')->assertJsonPath('offer_template', true);
    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'text', 'text' => 'Hola', 'preset' => 'tomorrow_9'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'text', 'text' => '  ', 'preset' => 'in_1h'])->assertStatus(422)->assertJsonPath('reason', 'invalid');
    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'template', 'template_id' => 'tpl_X', 'preset' => 'monday_9'])
        ->assertStatus(422)->assertJsonPath('reason', 'invalid');
});

it('la política decide al enviarlo: si a esa hora ya no se puede, no sale y avisa a quien lo programó', function () {
    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'text', 'text' => 'Te escribo luego', 'preset' => 'tomorrow_9'])->assertCreated();
    // Algo cambió antes del envío: la ventana se cerró (el cliente no volvió a escribir y pasaron las 24 h antes).
    ($this->in)(fn () => $this->chat->forceFill(['window_expires_at' => now()->addHours(2)])->save());

    $this->travelTo(CarbonImmutable::parse('2026-12-11 09:00:10', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();

    expect(ilOutbound($this))->toBe([]);
    ($this->in)(function () {
        $s = ScheduledInboxMessage::query()->sole();
        expect($s->status)->toBe('failed')
            ->and($s->reason)->not->toBeNull()
            ->and(ConversationEvent::query()->where('kind', 'scheduled_failed')->count())->toBe(1);
    });
    expect(DB::table('notices')->where('kind', 'conversation.scheduled_failed')->where('user_id', $this->owner->id)->count())->toBe(1);
});

it('se cancela o se envía ya, y lo enviado o cancelado no se toca otra vez', function () {
    $a = $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'text', 'text' => 'Primero', 'preset' => 'in_1h'])->json('data.id');
    $b = $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'text', 'text' => 'Segundo', 'preset' => 'in_1h'])->json('data.id');

    $this->actingAs($this->owner)->deleteJson("{$this->url}/scheduled/{$a}")->assertOk();
    $this->actingAs($this->owner)->deleteJson("{$this->url}/scheduled/{$a}")->assertStatus(409);
    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled/{$a}/send-now")->assertStatus(409);

    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled/{$b}/send-now")->assertOk()->assertJsonPath('data.status', 'queued');
    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled/{$b}/send-now")->assertStatus(409);

    $this->travel(2)->hours();
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(collect(ilOutbound($this))->map(fn (Message $m) => $m->payload['text'] ?? null)->all())->toBe(['Segundo']);
});

it('un proceso que murió a mitad no manda dos veces: el siguiente intento lo da por enviado', function () {
    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'text', 'text' => 'Solo una vez', 'preset' => 'in_1h'])->assertCreated();
    $this->travel(61)->minutes();
    $id = ($this->in)(fn () => ScheduledInboxMessage::query()->sole()->id);
    // El primer proceso lo tomó y lo envió, pero murió antes de marcarlo.
    ($this->in)(function () use ($id) {
        $later = app(ScheduledMessages::class);
        expect($later->claim($id))->toBeTrue();
        $later->deliver($this->ws, $id);
        ScheduledInboxMessage::query()->whereKey($id)->update(['status' => 'sending', 'locked_until' => now()->subMinute()]);
    });
    $this->artisan('igr:inbox:later')->assertSuccessful();

    expect(ilOutbound($this))->toHaveCount(1)
        ->and(($this->in)(fn () => ScheduledInboxMessage::query()->sole()->status))->toBe('sent');
});

it('entra en exportar y borrar los datos del contacto', function () {
    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'text', 'text' => 'Mañana te confirmo', 'preset' => 'tomorrow_9'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['preset' => 'tomorrow_9'])->assertCreated();

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact));
    expect($export['scheduled_messages'] ?? null)->toHaveCount(1)
        ->and($export['scheduled_messages'][0]['text'])->toBe('Mañana te confirmo');

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact));
    expect(DB::table('inbox_scheduled_messages')->count())->toBe(0)
        ->and(DB::table('inbox_reminders')->count())->toBe(0);
});

it('«Editar» cambia el texto y la hora sin cancelarlo, con las mismas reglas, y no toca uno que ya salió (0.78.0)', function () {
    $id = $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['type' => 'text', 'text' => 'Te escribo a las 3', 'at' => '2026-12-10T15:00'])->json('data.id');
    $edit = fn (array $body) => $this->actingAs($this->owner)->patchJson("{$this->url}/scheduled/{$id}", $body);

    // Solo el texto: la hora queda igual. Solo la hora: el texto queda igual.
    expect($edit(['text' => 'Te escribo a las 4'])->assertOk()->json('data.local'))->toBe('2026-12-10T15:00');
    $edit(['at' => '2026-12-10T16:00'])->assertOk()->assertJsonPath('data.local', '2026-12-10T16:00');
    $listed = $this->actingAs($this->owner)->getJson("{$this->url}/later")->json('data.scheduled');
    expect($listed)->toHaveCount(1)->and($listed[0]['id'])->toBe($id)->and($listed[0]['text'])->toBe('Te escribo a las 4')
        ->and(DB::table('inbox_scheduled_messages')->value('payload'))->not->toContain('Te escribo');

    // Las reglas de programar: la ventana de 24 horas, una hora que ya pasó y un texto vacío.
    $edit(['preset' => 'monday_9'])->assertStatus(422)->assertJsonPath('reason', 'window');
    $edit(['at' => '2026-12-10T08:00'])->assertStatus(422)->assertJsonPath('reason', 'when');
    $edit(['text' => '  '])->assertStatus(422)->assertJsonPath('reason', 'invalid');

    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:01:00', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(ilOutbound($this))->toBe([]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 16:00:30', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(ilOutbound($this)[0]->payload['text'] ?? null)->toBe('Te escribo a las 4');
    $edit(['text' => 'Tarde'])->assertStatus(409);
});

it('«Enviar más tarde» se cancela si el cliente escribe antes, cuando así se eligió: no sale, la historia lo dice y lo demás sigue (0.84.0)', function () {
    $schedule = fn (array $body) => $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", $body + ['type' => 'text'])->assertCreated();
    $schedule(['at' => '2026-12-10T16:00', 'text' => '¿Pudiste revisar la propuesta?', 'cancel_on_reply' => true]);
    $schedule(['at' => '2026-12-10T16:00', 'text' => 'Te espero mañana a las 9.']);
    $this->actingAs($this->owner)->getJson("{$this->url}/later")->assertOk()
        ->assertJsonPath('data.scheduled.0.cancel_on_reply', true)->assertJsonPath('data.scheduled.1.cancel_on_reply', false);

    ilInbound($this, 'wamid.L2', 'Ya la revisé, me gustó');

    $this->actingAs($this->owner)->getJson("{$this->url}/later")->assertOk()->assertJsonCount(1, 'data.scheduled')->assertJsonPath('data.scheduled.0.text', 'Te espero mañana a las 9.');
    ($this->in)(function () {
        $gone = ScheduledInboxMessage::query()->where('cancel_on_reply', true)->sole();
        expect($gone->status)->toBe('cancelled')->and($gone->reason)->toBe('replied')->and($gone->cancelled_at)->not->toBeNull();
    });
    $line = collect($this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('events'))->where('kind', 'scheduled_cancelled');
    expect($line)->toHaveCount(1)->and($line->first()['data']['user'])->toBe($this->owner->name);

    // Otro mensaje del cliente no lo repite, y a su hora sale solo el que seguía en pie.
    ilInbound($this, 'wamid.L3', '¿A qué hora era?');
    $this->travelTo(CarbonImmutable::parse('2026-12-10 16:01:00', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(collect(ilOutbound($this))->map(fn (Message $m) => $m->payload['text'] ?? null)->filter()->values()->all())->toBe(['Te espero mañana a las 9.'])
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'scheduled_cancelled')->count()))->toBe(1);
});

it('«Editar» también prende o apaga «Cancelar si el cliente escribe antes», y lo que ya se está enviando no se cancela (0.84.0)', function () {
    $id = $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['at' => '2026-12-10T16:00', 'type' => 'text', 'text' => 'Te confirmo a las 4'])->json('data.id');
    $this->actingAs($this->owner)->patchJson("{$this->url}/scheduled/{$id}", ['cancel_on_reply' => true])->assertOk();
    $row = ($this->in)(fn () => ScheduledInboxMessage::query()->sole());
    expect($row->cancel_on_reply)->toBeTrue()->and($row->send_at->toIso8601String())->toBe('2026-12-10T21:00:00+00:00')->and($row->payload['text'])->toBe('Te confirmo a las 4');

    // El comando ya lo tomó: sale, aunque el cliente escriba en ese momento.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 16:00:30', 'America/Bogota'));
    ($this->in)(fn () => app(ScheduledMessages::class)->claim($row->id));
    ilInbound($this, 'wamid.L4', 'Hola');
    expect(($this->in)(fn () => $row->refresh()->status))->toBe('sending');
});
