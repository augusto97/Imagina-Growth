<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\CurrentWorkspace;

require_once __DIR__.'/../Feature/Api/ApiHelpers.php';
require_once __DIR__.'/../Feature/Bookings/BookingFixtures.php';

/*
 * Los casos por la API (0.94.0, hub/CLAUDE.md §4): el token de un negocio no lee los casos de otro ni sabe que existen, y no abre uno con una
 * persona, un chat, un pedido o una cita que no son suyos.
 */

beforeEach(function () {
    apiEntitlements();
    $this->useIngestInfrastructure();
    foreach (['a', 'b'] as $k) {
        $ws = $this->workspaceFor($this->userWith2fa(), "Negocio {$k}");
        $this->connectedSite($ws, "{$k}.test");
        $made = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']);
            $wa = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => "500{$k}"]);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $wa->id, 'status' => 'open', 'last_message_at' => now()]);
            $order = Order::query()->create(['workspace_id' => $ws->id, 'site_id' => Site::query()->value('id'), 'external_id' => '77', 'number' => '77', 'contact_id' => $contact->id, 'status' => 'completed',
                'is_paid' => true, 'currency' => 'COP', 'total' => '1000.00', 'created_at' => now(), 'updated_at' => now(), 'projected_at' => now()]);
            $visit = Appointment::query()->create(['workspace_id' => $ws->id, 'service_id' => bookingService($ws)->id, 'contact_id' => $contact->id, 'status' => 'booked', 'channel' => 'manual',
                'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
            $case = app(CaseDesk::class)->open(new CaseInput(kind: 'claim', what: "Secreto de {$k}", contact: $contact, tell: false), 'team');

            return compact('contact', 'chat', 'order', 'visit', 'case');
        });
        [$token] = apiToken($ws, ['cases:read', 'cases:write', 'contacts:pii']);
        $this->{$k} = (object) ($made + compact('ws', 'token'));
    }
    $this->create = fn (array $data, array $headers = []) => $this->postJson('/api/v1/cases', $data + ['kind' => 'claim', 'what' => 'Llegó roto'], apiHeaders($this->b->token, $headers));
});

it('el token de un negocio solo ve sus casos, aunque pida los de otro por su código, su número o su persona', function () {
    $read = fn (string $path) => $this->getJson('/api/v1/cases'.$path, apiHeaders($this->b->token));

    expect($read('')->assertOk()->json('data.*.id'))->toBe([$this->b->case->publicId()])
        ->and($read('?number='.$this->a->case->number)->json('data.*.what'))->toBe(['Secreto de b']) // los dos tienen un 1001
        ->and($read('?contact_id='.$this->a->contact->publicId())->json('data'))->toBe([]);
    $read('/'.$this->a->case->publicId())->assertNotFound()->assertJsonPath('error.code', 'not_found');
});

it('no abre un caso con una persona, un chat, un pedido o una cita de otro negocio', function () {
    $mine = ['contact_id' => $this->b->contact->publicId()];
    foreach (['contact_id' => ['contact_id' => $this->a->contact->publicId()], 'conversation_id' => ['conversation_id' => $this->a->chat->publicId()],
        'order_id' => $mine + ['order_id' => $this->a->order->publicId()], 'appointment_id' => $mine + ['appointment_id' => $this->a->visit->publicId()]] as $field => $data) {
        ($this->create)($data)->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => [$field]]]);
    }

    expect(SupportCase::withoutWorkspaceScope()->count())->toBe(2);
});

it('lo mismo escrito, la misma clave y el mismo número de pedido no se cruzan entre dos negocios', function () {
    $case = app(CurrentWorkspace::class)->run($this->a->ws, fn () => app(CaseDesk::class)->open(new CaseInput(kind: 'claim', what: 'Llegó roto', contact: $this->a->contact, tell: false), 'api', null, 'api-x'));
    $id = ($this->create)(['contact_id' => $this->b->contact->publicId(), 'reference' => '77'], ['Idempotency-Key' => 'x'])->assertCreated()->assertJsonPath('data.order_id', $this->b->order->publicId())->json('data.id');

    expect($id)->not->toBe($case->publicId())->and(SupportCase::withoutWorkspaceScope()->where('workspace_id', $this->a->ws->id)->count())->toBe(2);
});
