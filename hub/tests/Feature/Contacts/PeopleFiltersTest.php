<?php

require_once __DIR__.'/../Leads/LeadsHelpers.php';

use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Models\ContactRelationshipType;
use App\Domain\Messaging\Models\Message;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Personas (0.32.0, K13, modulos.md M03): filtros por «¿Quién es?», por un campo propio y por «escribió en los últimos N
 * días», la columna «Último mensaje» y «Guardar como grupo», que convierte los filtros en un grupo con las mismas
 * personas que se ven en la lista.
 */

beforeEach(function () {
    leadsSetUp($this);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    $this->base = "/api/w/{$this->ws->publicId()}/contacts";
    $this->ana = leadsContact($this, ['custom_attributes' => ['talla' => 'M', 'barrio' => 'Laureles']]);
    $this->luis = leadsContact($this, ['email' => 'luis@correo.co', 'first_name' => 'Luis', 'last_name' => 'Pérez', 'relationship' => 'personal', 'custom_attributes' => ['talla' => 'L']]);
    $this->caro = leadsContact($this, ['email' => 'caro@correo.co', 'first_name' => 'Caro', 'last_name' => 'Díaz', 'relationship' => 'customer']);
    $this->wa = strtoupper((string) Str::ulid());
    DB::table('channel_accounts')->insert(['id' => $this->wa, 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);
});

function pfWrote($test, $contact, $at, string $text = 'Hola, ¿tienen envíos?'): void
{
    leadsRun($test, function () use ($test, $contact, $at, $text) {
        $conversation = strtoupper((string) Str::ulid());
        DB::table('conversations')->insert(['id' => $conversation, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa,
            'status' => 'open', 'ai_mode' => 'auto', 'last_inbound_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        $message = Message::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'conversation_id' => $conversation,
            'channel_account_id' => $test->wa, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox',
            'status' => 'received', 'payload' => ['type' => 'text', 'text' => $text]]);
        $message->forceFill(['created_at' => $at])->save();
    });
}

function pfNames($test, string $query = ''): array
{
    return collect($test->actingAs($test->owner)->getJson($test->base.$query)->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
}

it('filtra por «¿Quién es?», también por un tipo propio', function () {
    $type = leadsRun($this, fn () => ContactRelationshipType::query()->create(['workspace_id' => $this->ws->id, 'key' => 'c_abcdefghij', 'name' => 'Aliado',
        'icon' => 'handshake', 'is_business' => false, 'marketing' => false, 'ai_replies' => false, 'alerts' => false, 'position' => 0]));
    leadsRun($this, fn () => $this->ana->forceFill(['relationship' => $type->key])->save());

    expect(pfNames($this, '?relationship=customer'))->toBe(['Caro Díaz'])
        ->and(pfNames($this, '?relationship=personal'))->toBe(['Luis Pérez'])
        ->and(pfNames($this, '?relationship=c_abcdefghij'))->toBe(['Ana Ruiz']);
    $this->actingAs($this->owner)->getJson($this->base.'?relationship=inventado')->assertUnprocessable();
});

it('filtra por un campo propio con o sin valor y por quién escribió en los últimos N días', function () {
    leadsRun($this, fn () => ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'talla', 'label' => 'Talla', 'type' => 'enum', 'options' => ['S', 'M', 'L'], 'position' => 0]));
    leadsRun($this, fn () => ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'barrio', 'label' => 'Barrio', 'type' => 'text', 'position' => 1]));
    pfWrote($this, $this->ana, now()->subDays(2));
    pfWrote($this, $this->luis, now()->subDays(20));

    expect(pfNames($this, '?field=talla'))->toBe(['Ana Ruiz', 'Luis Pérez'])
        ->and(pfNames($this, '?field=talla&field_value=M'))->toBe(['Ana Ruiz'])
        ->and(pfNames($this, '?field=barrio&field_value=laur'))->toBe(['Ana Ruiz'])
        ->and(pfNames($this, '?wrote_days=7'))->toBe(['Ana Ruiz'])
        ->and(pfNames($this, '?wrote_days=30'))->toBe(['Ana Ruiz', 'Luis Pérez'])
        ->and(pfNames($this, '?field=noexiste'))->toBe([]);
});

it('cada fila trae lo último que escribió, en una consulta', function () {
    pfWrote($this, $this->ana, now()->subHours(3), 'Quiero la talla M en azul');

    DB::enableQueryLog();
    $rows = collect($this->actingAs($this->owner)->getJson($this->base)->assertOk()->json('data'))->keyBy('name');
    $messageQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from `messages`'))->count();
    DB::disableQueryLog();

    expect($rows['Ana Ruiz']['last_message']['text'])->toBe('Quiero la talla M en azul')
        ->and($rows['Ana Ruiz']['last_message']['channel'])->toBe('whatsapp')
        ->and($rows['Caro Díaz']['last_message'])->toBeNull()
        ->and($messageQueries)->toBe(1);
});

it('guarda los filtros como un grupo con las mismas personas de la lista', function () {
    leadsRun($this, fn () => ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'talla', 'label' => 'Talla', 'type' => 'enum', 'options' => ['S', 'M', 'L'], 'position' => 0]));
    pfWrote($this, $this->ana, now()->subDays(2));
    pfWrote($this, $this->luis, now()->subDays(3));

    $filters = ['relationship' => 'customer', 'field' => 'talla', 'wrote_days' => 7, 'q' => 'ana'];
    $listed = pfNames($this, '?'.http_build_query(array_diff_key($filters, ['q' => 1])));
    expect($listed)->toBe(['Ana Ruiz']);

    $response = $this->actingAs($this->owner)->postJson($this->base.'/save-as-group', $filters + ['name' => 'Escribieron y tienen talla'])
        ->assertCreated()->assertJsonPath('search_ignored', true);
    $segment = leadsRun($this, fn () => Segment::findByPublicId((string) $response->json('segment.id')));
    expect($segment->kind)->toBe(Segment::KIND_DYNAMIC)
        ->and(collect($segment->definition['conditions'])->pluck('type')->all())->toBe(['attribute', 'attribute', 'chat'])
        ->and(DB::table('segment_memberships')->where('segment_id', $segment->id)->pluck('contact_id')->all())->toBe([$this->ana->id]);

    // Sin filtros que guardar (solo la búsqueda) no crea nada; sin permiso de marketing tampoco.
    $this->actingAs($this->owner)->postJson($this->base.'/save-as-group', ['q' => 'ana', 'name' => 'Nada'])->assertUnprocessable()->assertJsonValidationErrors('filters');
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->postJson($this->base.'/save-as-group', $filters + ['name' => 'Otro'])->assertForbidden();
});

it('los filtros de siempre también se guardan como grupo (alcance, compras, consentimiento y temperatura)', function () {
    $this->actingAs($this->owner)->postJson($this->base.'/save-as-group', ['reach' => 'whatsapp', 'buyers' => '0', 'consent' => 'email', 'temperature' => 'hot', 'name' => 'Todo'])
        ->assertCreated()
        ->assertJsonPath('segment.name', 'Todo');
    $segment = leadsRun($this, fn () => Segment::query()->where('name', 'Todo')->firstOrFail());
    expect(collect($segment->definition['conditions'])->map(fn ($c) => $c['type'].':'.($c['field'] ?? $c['channel'] ?? ''))->all())
        ->toBe(['attribute:reach', 'purchase:orders_count', 'consent:email', 'lead:open_temperature']);
});
