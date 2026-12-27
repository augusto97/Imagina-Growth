<?php

declare(strict_types=1);

use App\Domain\Bookings\Listeners\AppointmentReply;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Jobs\ClassifyInboundMessage;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\Feature\Messaging\Support\MailboxFixtures;

/*
 * Un correo en el resto de la app (0.96.0): se ve en la bandeja con su asunto, puede ser un lead, dispara automatizaciones, sale por la API y
 * los webhooks, y no hace lo que solo puede pedir quien de verdad es esa persona.
 */

require_once __DIR__.'/../Api/ApiHelpers.php';

uses(MailboxFixtures::class);

beforeEach(function () {
    $this->setUpMailbox();
    $this->travelTo('2026-12-17 15:00:00');
});

it('en la bandeja se ve quién escribió y de qué es, y se filtra como los demás canales', function () {
    $this->arrives($this->mail('¿Cuánto cuesta pintar una sala?'));
    $this->arrives($this->mail('Hola', from: 'nadie@cliente.example', subject: ''));
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?channel=email")->assertOk()->json('data');

    expect($list)->toHaveCount(2)->and(array_column($list, 'channel'))->toBe(['email', 'email'])->and(array_column($list, 'subject'))->toContain('Pintura para la sala');
    // Quien no firmó sale con su correo tapado, nunca vacío ni completo.
    expect((string) json_encode($list, JSON_UNESCAPED_UNICODE))->toContain('Luisa Gómez')->not->toContain('nadie@cliente.example');
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?channel=whatsapp")->assertOk()->assertJsonCount(0, 'data');

    // El canal cuenta entre los que conversan, aparte del correo con el que se envía.
    expect(app(WorkspaceFeatures::class)->for($this->ws)['connections']['channels'])->toContain('mailbox', 'email', 'whatsapp');
});

it('quien atiende chats también atiende los correos', function () {
    $this->arrives($this->mail('¿Cuánto cuesta?'));
    $chat = $this->mailChats()->sole();
    $advisor = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    DB::table('conversations')->where('id', $chat->id)->update(['assignee_id' => $advisor->id]);

    $this->actingAs($advisor)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}")->assertOk()->assertJsonPath('subject', 'Pintura para la sala');
    $this->actingAs($advisor)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/messages", ['type' => 'text', 'text' => 'Con gusto', 'client_id' => (string) Str::uuid()])->assertSuccessful();
    expect($this->sentCount())->toBe(1);
});

it('un correo que quiere comprar es un lead que llegó por correo', function () {
    $this->arrives($this->mail('Quiero comprar 20 galones, ¿me cotizan?'));
    $chat = $this->mailChats()->sole();
    $chat->forceFill(['intent' => 'purchase', 'intent_confidence' => 0.9])->save();

    $lead = ($this->in)(fn () => Lead::query()->first());
    expect($lead?->origin)->toBe('email')->and($lead?->contact_id)->toBe($chat->contact_id);
});

it('una automatización empieza con un correo y le contesta en su hilo', function () {
    $flow = ($this->in)(function () {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Acuse', 'trigger' => ['type' => 'event', 'event' => 'email.inbound', 'filters' => []], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'chat', 'type' => 'chat_reply', 'config' => ['text' => 'Hola {{ contacto.nombre }}, ya lo estamos mirando.']]],
                'edges' => [['from' => 'trigger', 'to' => 'chat']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
    $this->arrives($this->mail('¿Cuánto cuesta?'));
    $this->runWorker();
    $this->artisan('igr:flows:tick');

    expect(DB::table('flow_runs')->where('flow_id', $flow->id)->count())->toBe(1)->and($this->sentCount())->toBe(1)
        ->and(trim($this->lastSent()->text))->toStartWith('Hola Luisa, ya lo estamos mirando.')->and($this->lastSent()->subject)->toBe('Re: Pintura para la sala');
});

it('la API muestra el chat y sus archivos, sin los que van dentro del texto', function () {
    $this->arrives($this->mail('Te mando el plano', also: fn (Email $m) => $m->html('<p>Plano <img src="cid:logo"></p>')->embed(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'logo', 'image/png')
        ->attach("%PDF-1.4\n%%EOF", 'Plano.pdf', 'application/pdf')));
    [$token] = apiToken($this->ws, ['conversations:read']);
    $chat = $this->mailChats()->sole()->publicId();

    $this->getJson('/api/v1/conversations?channel=email', apiHeaders($token))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.channel', 'email');
    $files = $this->getJson("/api/v1/conversations/{$chat}/messages", apiHeaders($token))->assertOk()->json('data.0.attachments');
    expect($files)->toHaveCount(1)->and($files[0]['name'])->toBe('Plano.pdf');
});

it('«Confirmo» por correo solo vale si se sabe que lo escribió esa persona', function (bool $signed) {
    Queue::fake([ClassifyInboundMessage::class]);
    $service = strtoupper((string) Str::ulid());
    $this->arrives($this->mail('Hola'));
    $contact = $this->mailChats()->sole()->contact_id;
    $id = strtoupper((string) Str::ulid());
    DB::table('appointments')->insert(array_intersect_key(['id' => $id, 'workspace_id' => $this->ws->id, 'service_id' => $service, 'contact_id' => $contact, 'status' => 'booked', 'origin' => 'manual',
        'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour(), 'timezone' => 'America/Bogota', 'manage_token' => 'tok'.strtolower($id), 'created_at' => now(), 'updated_at' => now()],
        array_flip(Schema::getColumnListing('appointments'))));

    $email = $this->arrives($this->mail('Confirmo', subject: 'Tu cita', signed: $signed));
    ($this->in)(fn () => app(AppointmentReply::class)->handle(new InboundMessageReceived($this->ws->id, (string) $email->message_id, $email->conversation_id, $contact, false)));

    expect($email->state)->toBe(InboundEmail::CHAT)->and(($this->in)(fn () => Appointment::query()->findOrFail($id))->status)->toBe($signed ? 'confirmed' : 'booked');
})->with(['con la firma de su dominio' => true, 'sin comprobar' => false]);
