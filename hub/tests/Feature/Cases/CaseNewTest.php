<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * «Abrir un caso» en el panel (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.3): con lo que ya se habló, el mensaje a la vista antes de mandarlo y uno
 * solo aunque la red esté lenta. Ayudas con el prefijo `cop`.
 */

beforeEach(function () {
    Storage::fake('local');
    casSetup($this);
});

/** Algo que se escribió en el chat. Con `$mime`, un archivo. */
function copSaid($test, Conversation $chat, string $text, string $direction = 'in', ?CarbonImmutable $at = null, ?string $mime = null, string $kind = 'image'): ?MessageAttachment
{
    return casIn($test, function () use ($test, $chat, $text, $direction, $at, $mime, $kind): ?MessageAttachment {
        $at ??= CarbonImmutable::now();
        $message = Message::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $chat->contact_id, 'channel' => 'whatsapp', 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
            'channel_account_id' => $chat->channel_account_id, 'provider' => 'meta_cloud', 'status' => 'delivered', 'conversation_id' => $chat->id, 'payload' => ['text' => $text]]);
        DB::table('messages')->where('id', $message->id)->update(['created_at' => $at->utc()->format('Y-m-d H:i:s')]);
        if ($mime === null) {
            return null;
        }
        Storage::disk('local')->put($path = 'inbox/'.$test->ws->id.'/a-'.$message->id, 'contenido');

        return MessageAttachment::query()->create(['workspace_id' => $test->ws->id, 'message_id' => $message->id, 'kind' => $kind, 'mime' => $mime, 'size' => 9, 'disk_path' => $path, 'created_at' => $at]);
    });
}

function copUrl($test, string $path = ''): string
{
    return "/api/w/{$test->ws->publicId()}/cases".$path;
}

/** Lo que necesita la ventana. @param  array<string, string>  $query */
function copWindow($test, array $query, ?User $as = null): TestResponse
{
    return $test->actingAs($as ?? $test->owner)->getJson(copUrl($test, '/new?'.http_build_query($query)));
}

/** @param  array<string, mixed>  $data */
function copOpen($test, array $data, ?User $as = null): TestResponse
{
    return $test->actingAs($as ?? $test->owner)->post(copUrl($test), $data + ['kind' => 'claim', 'what' => 'Llegó con la tapa rota.', 'client_id' => 'c1'], ['Accept' => 'application/json']);
}

function copOrder($test, ?Contact $contact = null, string $number = '4521'): Order
{
    return casIn($test, fn () => Order::query()->create(['workspace_id' => $test->ws->id, 'site_id' => DB::table('sites')->where('workspace_id', $test->ws->id)->value('id'), 'external_id' => $number, 'number' => $number,
        'contact_id' => ($contact ?? $test->contact)->id, 'status' => 'completed', 'currency' => 'COP', 'total' => '95000', 'total_ws' => '95000', 'created_at' => now()->subDays(3), 'updated_at' => now()]));
}

it('la ventana trae a la persona, los tipos con su fecha, el último mensaje, sus fotos ya marcadas y el mensaje que le va a llegar', function () {
    $chat = casChat($this);
    copSaid($this, $chat, 'Hola, me llegó el pedido');
    $photo = copSaid($this, $chat, '', mime: 'image/jpeg');
    $audio = copSaid($this, $chat, '', mime: 'audio/ogg', kind: 'audio');
    $ours = copSaid($this, $chat, '', 'out', mime: 'image/png');
    copSaid($this, $chat, 'La tapa está rota y se regó la mitad', at: CarbonImmutable::now()->addMinute());
    copOrder($this);
    $data = copWindow($this, ['conversation' => $chat->publicId()])->assertOk()->json('data');

    expect($data['contact'])->toMatchArray(['id' => $this->contact->publicId(), 'name' => 'Ana'])->and($data['conversation_id'])->toBe($chat->publicId())
        ->and($data['number'])->toBe(1001)->and(array_column($data['kinds'], 'key'))->toBe(['request', 'complaint', 'claim', 'return', 'warranty', 'suggestion'])
        ->and($data['kinds'][2])->toMatchArray(['days' => 15, 'due_on' => '2027-01-26', 'message' => 'Abrimos tu caso 1001 el 4 de enero a las 8:00 a. m. Te respondemos a más tardar el 26 de enero. Aquí ves en qué va: {enlace}'])
        ->and($data['said_at'])->toBeNull()->and($data['text'])->toBe("Hola, me llegó el pedido\nLa tapa está rota y se regó la mitad")->and($data['ai'])->toBeFalse()
        ->and(array_map(fn (array $f): array => [$f['id'], $f['chosen']], $data['files']))->toBe([[$photo->publicId(), true], [$audio->publicId(), false]])
        ->and(array_column($data['files'], 'id'))->not->toContain($ours->publicId())->and($data['limits'])->toMatchArray(['files' => 5, 'fileMb' => 10])
        ->and($data['orders'][0])->toMatchArray(['number' => '4521', 'currency' => 'COP'])->and($data['appointments'])->toBe([])->and($data['open'])->toBe([])->and($data['solved'])->toBe([])
        ->and($data['owner'])->toMatchArray(['name' => $this->owner->name])->and($data['team'])->toBeNull()->and($data['route'])->toMatchArray(['via' => 'chat', 'channel' => 'whatsapp']);
    // El mensaje que se ve es el que sale, con su enlace.
    $case = copOpen($this, ['conversation' => $chat->publicId(), 'attachments' => [$photo->publicId()]])->assertCreated()->json('data');
    expect(casTexts($this))->toBe([str_replace('{enlace}', $case['link'], $data['kinds'][2]['message'])])->and($case['history'][0]['files'][0])->toMatchArray(['theirs' => true, 'image' => true]);
});

it('en WhatsApp lo mismo llega partido en varios mensajes: sin IA, «Qué pasó» trae los seguidos, sin el saludo solo ni lo de hace rato', function () {
    $chat = casChat($this);
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse('2027-01-04 '.$time, 'America/Bogota');
    copSaid($this, $chat, '¿Tienen la crema de 50 ml?', at: $at('06:00'));
    copSaid($this, $chat, 'Sí, claro', 'out', $at('06:01'));
    copSaid($this, $chat, 'Hola, buenos días', at: $at('07:40'));
    copSaid($this, $chat, 'Hola, ¿en qué te ayudo?', 'out', $at('07:41'));
    copSaid($this, $chat, 'La crema me llegó destapada', at: $at('07:45'));
    copSaid($this, $chat, 'y se regó en la caja', at: $at('07:46'));
    expect(copWindow($this, ['conversation' => $chat->publicId()])->json('data.text'))->toBe("La crema me llegó destapada\ny se regó en la caja");
    // Después solo mandó una foto: vale lo último que escribió.
    copSaid($this, $chat, '', at: $at('07:55'), mime: 'image/jpeg');
    expect(copWindow($this, ['conversation' => $chat->publicId()])->json('data.text'))->toBe("La crema me llegó destapada\ny se regó en la caja");
});

it('desde el perfil o desde la lista abre el de quien llamó, y dice cuándo lo dijo', function () {
    $rosa = casPerson($this, 'Rosa');
    $data = copWindow($this, ['contact' => $rosa->publicId()])->assertOk()->json('data');
    expect($data)->toMatchArray(['conversation_id' => null, 'text' => null, 'files' => [], 'orders' => [], 'ai' => false])->and($data['route'])->toMatchArray(['via' => 'page', 'missing' => ['address']]);
    // Llamó el viernes por la tarde: el plazo se cuenta desde ese día.
    $dates = $this->actingAs($this->owner)->getJson(copUrl($this, '/new/dates?'.http_build_query(['contact' => $rosa->publicId(), 'received' => '2026-12-31T16:10'])))->assertOk()->json('data');
    expect($dates['kinds'][0])->toMatchArray(['due_on' => '2027-01-25', 'message' => 'Abrimos tu caso 1001 con lo que nos dijiste el 31 de diciembre a las 4:10 p. m. Te respondemos a más tardar el 25 de enero. Aquí ves en qué va: {enlace}']);
    $case = copOpen($this, ['contact' => $rosa->publicId(), 'received' => '2026-12-31T16:10'])->assertCreated()->json('data');
    expect($case)->toMatchArray(['number' => 1001, 'via' => 'team', 'due_on' => '2027-01-25', 'received_at' => '2026-12-31T21:10:00+00:00', 'by' => $this->owner->name])->and($case['history'][0]['sent'])->toMatchArray(['via' => 'page']);
    copOpen($this, ['contact' => $rosa->publicId(), 'received' => '2027-01-04T10:00', 'client_id' => 'c2'])->assertUnprocessable()->assertJsonPath('reason', 'received');
});

it('si el último mensaje del cliente es de otro día, propone contar desde ese', function () {
    $chat = casChat($this);
    copSaid($this, $chat, 'Me llegó dañado', at: CarbonImmutable::parse('2027-01-02 11:20', 'America/Bogota'));
    copSaid($this, $chat, 'Ya lo miramos', 'out', CarbonImmutable::parse('2027-01-04 07:50', 'America/Bogota'));
    expect(copWindow($this, ['conversation' => $chat->publicId()])->json('data'))->toMatchArray(['said_at' => '2027-01-02T11:20'])
        ->and(copWindow($this, ['conversation' => $chat->publicId()])->json('data.kinds.2.message'))->toContain('con lo que nos dijiste el 2 de enero a las 11:20 a. m.');
});

it('dos toques, o una red lenta, son un solo caso y un solo mensaje', function () {
    $chat = casChat($this);
    $photo = copSaid($this, $chat, '', mime: 'image/jpeg');
    $body = fn (): array => ['conversation' => $chat->publicId(), 'attachments' => [$photo->publicId()], 'files' => [UploadedFile::fake()->image('caja.png', 10, 10)], 'client_id' => 'toque-1', 'subject' => 'Tapa rota'];
    $first = copOpen($this, $body())->assertCreated()->json('data');
    $again = copOpen($this, $body())->assertCreated()->json('data');
    expect($again['id'])->toBe($first['id'])->and($first['title'])->toBe('Tapa rota')->and(casTexts($this))->toHaveCount(1)
        ->and(casIn($this, fn () => SupportCase::query()->count()))->toBe(1)->and(casIn($this, fn () => SupportCaseFile::query()->count()))->toBe(2)
        ->and(Storage::disk('local')->allFiles('cases'))->toHaveCount(2);
});

it('se puede abrir sin decírselo al cliente', function () {
    $chat = casChat($this);
    $case = copOpen($this, ['conversation' => $chat->publicId(), 'tell' => false])->assertCreated()->json('data');
    expect(casTexts($this))->toBe([])->and($case['history'][0]['sent'])->toBeNull();
});

it('avisa que ya tiene uno abierto o uno que se acaba de responder, y a quien no los puede ver solo le dice el número', function () {
    $chat = casChat($this);
    $open = casOpen($this, ['subject' => 'Tapa rota', 'tell' => false]);
    $solved = casOpen($this, ['subject' => 'Cobro doble', 'tell' => false]);
    casDo($this, fn (CaseDesk $d) => $d->resolve($solved, 'Era de otra compra.', [], false, $this->owner->id));
    $data = copWindow($this, ['conversation' => $chat->publicId()])->json('data');
    expect($data['open'])->toHaveCount(1)->and($data['open'][0])->toMatchArray(['id' => $open->publicId(), 'number' => 1001, 'title' => 'Tapa rota', 'due_on' => '2027-01-26'])
        ->and($data['solved'][0])->toMatchArray(['id' => $solved->publicId(), 'number' => 1002, 'title' => 'Cobro doble', 'reopen_until' => '2027-01-11']);
    $agent = casAgent($this);
    DB::table('conversations')->where('id', $chat->id)->update(['assignee_id' => $agent->id]);
    $theirs = copWindow($this, ['conversation' => $chat->publicId()], $agent)->assertOk()->json('data');
    expect($theirs['open'][0])->toMatchArray(['id' => null, 'number' => 1001, 'title' => '', 'contact' => null])->and($theirs['owner']['name'])->toBe($agent->name);
});

it('se lo puede dar a otra persona o a un equipo, y quien lo abrió lo sigue viendo', function () {
    [$agent, $laura] = [casAgent($this), casAgent($this)];
    $chat = casChat($this, more: ['assignee_id' => $agent->id]);
    $team = casIn($this, fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Soporte', 'member_ids' => [$laura->id], 'method' => 'round_robin']));
    copOpen($this, ['conversation' => $chat->publicId(), 'owner' => $laura->publicId()], $agent)->assertCreated()->assertJsonPath('data.owner.name', $laura->name)->assertJsonPath('data.by', $agent->name);
    copOpen($this, ['conversation' => $chat->publicId(), 'team' => $team->publicId(), 'client_id' => 'c2'], $agent)->assertCreated()->assertJsonPath('data.team.name', 'Soporte')->assertJsonPath('data.owner', null);
});

it('no abre con lo de otra persona ni sin permiso', function () {
    $chat = casChat($this);
    $other = casChat($this, casPerson($this, 'Luis', '+573005556677'));
    $theirs = copSaid($this, $other, '', mime: 'image/jpeg');
    $order = copOrder($this, casPerson($this, 'Pedro'), '7000');
    copOpen($this, ['conversation' => $chat->publicId(), 'attachments' => [$theirs->publicId()]])->assertUnprocessable()->assertJsonValidationErrors('attachments');
    copOpen($this, ['conversation' => $chat->publicId(), 'order' => $order->publicId()])->assertUnprocessable()->assertJsonValidationErrors('order');
    copOpen($this, ['conversation' => $chat->publicId(), 'what' => ' '])->assertUnprocessable()->assertJsonPath('reason', 'empty');
    copOpen($this, ['kind' => 'claim'])->assertUnprocessable();
    casSettings($this, ['kinds' => ['suggestion' => ['on' => false]]]);
    copOpen($this, ['conversation' => $chat->publicId(), 'kind' => 'suggestion'])->assertUnprocessable()->assertJsonPath('reason', 'kind');
    $agent = casAgent($this);
    copOpen($this, ['conversation' => $chat->publicId()], $agent)->assertNotFound();
    copOpen($this, ['contact' => $this->contact->publicId()], $agent)->assertNotFound();
    copWindow($this, ['conversation' => $chat->publicId()], $agent)->assertNotFound();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    copWindow($this, ['conversation' => $chat->publicId()], $viewer)->assertForbidden();
    copOpen($this, ['contact' => $this->contact->publicId()], $viewer)->assertForbidden();
    expect(casIn($this, fn () => SupportCase::query()->count()))->toBe(0);
});

it('lleva el pedido, la cita o la factura de los que habla', function () {
    $order = copOrder($this);
    $cita = casIn($this, function () {
        $service = BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Corte', 'slug' => 'corte', 'duration_min' => 30, 'active' => true]);

        return Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $service->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addMinutes(30), 'status' => 'completed']);
    });
    $window = copWindow($this, ['contact' => $this->contact->publicId()])->json('data');
    expect($window['appointments'][0])->toMatchArray(['id' => $cita->publicId(), 'service' => 'Corte'])->and($window['orders'][0]['id'])->toBe($order->publicId());
    copOpen($this, ['contact' => $this->contact->publicId(), 'order' => $order->publicId()])->assertCreated()->assertJsonPath('data.about.number', '4521');
    copOpen($this, ['contact' => $this->contact->publicId(), 'appointment' => $cita->publicId(), 'client_id' => 'c2'])->assertCreated()->assertJsonPath('data.about.service', 'Corte');
    copOpen($this, ['contact' => $this->contact->publicId(), 'reference' => 'FV-88', 'client_id' => 'c3'])->assertCreated()->assertJsonPath('data.reference', 'FV-88');
});

it('la IA propone de qué es y qué pasó con lo que se habló, una sola vez, y sin inventar', function () {
    $ai = FakeAiGateway::install()->replyJson(['tipo' => 'reclamo', 'asunto' => 'Tapa rota', 'que_paso' => 'El pedido 4521 llegó con la tapa rota. Pide uno nuevo.', 'pedido' => '4521']);
    $chat = casChat($this);
    $order = copOrder($this);
    copSaid($this, $chat, 'Hola, soy Ana. El pedido llegó con la tapa rota, escríbeme a ana@ejemplo.com');
    copSaid($this, $chat, 'Quiero uno nuevo', at: CarbonImmutable::now()->addMinute());
    expect(copWindow($this, ['conversation' => $chat->publicId()])->json('data.ai'))->toBeTrue()->and($ai->requests)->toBe([]);
    $ask = fn () => $this->actingAs($this->owner)->postJson(copUrl($this, '/new/ai'), ['conversation' => $chat->publicId()])->assertOk()->json('data');
    expect($ask())->toBe(['kind' => 'claim', 'subject' => 'Tapa rota', 'what' => 'El pedido 4521 llegó con la tapa rota. Pide uno nuevo.', 'order' => $order->publicId()])->and($ask()['kind'])->toBe('claim')->and($ai->requests)->toHaveCount(1)
        ->and($ai->requests[0]['request']->feature)->toBe('case_intake')->and((string) json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('Quiero uno nuevo')->not->toContain('ana@ejemplo.com')->not->toContain('soy Ana');
});

it('si la IA inventa una cifra, elige algo que el negocio no usa o no está, la ventana se usa igual', function () {
    $chat = casChat($this);
    copSaid($this, $chat, 'Me cobraron de más');
    $ask = fn () => $this->actingAs($this->owner)->postJson(copUrl($this, '/new/ai'), ['conversation' => $chat->publicId()])->assertOk()->json('data');
    $bad = ['tipo' => 'reclamo', 'asunto' => 'Cobro', 'que_paso' => 'Le cobraron $50.000 de más.', 'pedido' => 'ninguno'];
    FakeAiGateway::install()->replyJson($bad)->replyJson($bad);
    expect($ask())->toBeNull();
    // Otro mensaje: se vuelve a leer. Un tipo que no existe no se marca, y lo demás sirve.
    copSaid($this, $chat, 'Revisen por favor', at: CarbonImmutable::now()->addMinute());
    FakeAiGateway::install()->replyJson(['tipo' => 'ninguno', 'asunto' => 'Cobro de más', 'que_paso' => 'Dice que le cobraron de más.', 'pedido' => 'ninguno']);
    expect($ask())->toMatchArray(['kind' => null, 'what' => 'Dice que le cobraron de más.', 'order' => null]);
    copSaid($this, $chat, '¿Hola?', at: CarbonImmutable::now()->addMinutes(2));
    FakeAiGateway::install()->failWith('budget');
    expect($ask())->toBeNull();
    $mute = casChat($this, casPerson($this, 'Rosa', '+573001119922'));
    $quiet = FakeAiGateway::install();
    $this->postJson(copUrl($this, '/new/ai'), ['conversation' => $mute->publicId()])->assertOk()->assertJsonPath('data', null);
    expect($quiet->requests)->toBe([])->and(copWindow($this, ['conversation' => $mute->publicId()])->json('data.ai'))->toBeFalse();
});

it('los casos de una persona, para su perfil', function () {
    $first = casOpen($this, ['subject' => 'Tapa rota', 'tell' => false]);
    $second = casOpen($this, ['subject' => 'Cobro doble', 'tell' => false, 'ownerId' => $this->owner->id]);
    casOpen($this, ['contact' => casPerson($this, 'Luis'), 'tell' => false]);
    casDo($this, fn (CaseDesk $d) => $d->resolve($first, 'Ya quedó.', [], false, $this->owner->id));
    $rows = $this->actingAs($this->owner)->getJson(copUrl($this, '/for?contact='.$this->contact->publicId()))->assertOk()->json();
    expect(array_column($rows['data'], 'number'))->toBe([1002, 1001])->and($rows['data'][0]['title'])->toBe('Cobro doble');
    // Quien atiende a esa persona sin llevar sus casos ve que existen, y nada más.
    $agent = casAgent($this);
    casChat($this, more: ['assignee_id' => $agent->id]);
    $theirs = $this->actingAs($agent)->getJson(copUrl($this, '/for?contact='.$this->contact->publicId()))->assertOk()->json('data');
    expect($theirs[0])->toMatchArray(['id' => null, 'number' => 1002, 'title' => ''])->and($second->publicId())->not->toBe($theirs[0]['id']);
    $this->actingAs(casAgent($this))->getJson(copUrl($this, '/for?contact='.$this->contact->publicId()))->assertNotFound();
});
