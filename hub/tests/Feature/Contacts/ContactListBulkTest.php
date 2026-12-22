<?php

require_once __DIR__.'/../Leads/LeadsHelpers.php';
require_once __DIR__.'/../Bookings/BookingFixtures.php';

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Segments\Actions\RecomputeSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Support\DependencyIndex;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Clientes → Personas (modulos.md M03): filtros por grupo y temperatura, canales con consentimiento, lead y próxima cita
 * en la fila, exportar a CSV y agregar a un grupo fijo, con el acceso del rol y sin salirse del espacio de trabajo.
 */

beforeEach(function () {
    leadsSetUp($this);
    $this->base = "/api/w/{$this->ws->publicId()}/contacts";
    $this->ana = leadsContact($this, ['orders_count' => 2, 'revenue_total_ws' => 500000, 'last_seen_at' => now()]);
    $this->luis = leadsContact($this, ['email' => 'luis@correo.co', 'first_name' => 'Luis', 'last_name' => 'Pérez', 'city' => 'Cali', 'last_seen_at' => now()->subDay()]);
    leadsRun($this, fn () => DB::table('contact_consents')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'channel' => 'whatsapp',
        'purpose' => 'marketing', 'status' => 'granted', 'source' => 'admin', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]));
});

it('cada fila trae los canales con consentimiento y, para servicios, el lead abierto y la próxima cita', function () {
    $lead = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->luis->id, 'stage' => 'contacted', 'origin' => 'landing',
        'score' => 80, 'temperature' => 'hot', 'value_ws' => '900000', 'service' => 'Diseño de sonrisa', 'score_reasons' => [], 'source' => ['channel' => 'paid_meta'], 'last_activity_at' => now()]));
    $service = bookingService($this->ws);
    leadsRun($this, fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->luis->id, 'service_id' => $service->id,
        'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour(), 'status' => 'confirmed', 'channel' => 'manual', 'manage_token' => Str::random(40)]));

    $rows = collect($this->actingAs($this->owner)->getJson($this->base.'?services=1')->assertOk()->json('data'))->keyBy('name');
    expect($rows['Ana Ruiz']['consents'])->toBe(['whatsapp'])
        ->and($rows['Ana Ruiz']['lead'])->toBeNull()
        ->and($rows['Luis Pérez']['lead']['id'])->toBe($lead->publicId())
        ->and($rows['Luis Pérez']['lead']['stage_label'])->toBe('Contactado')
        ->and($rows['Luis Pérez']['lead']['temperature'])->toBe('hot')
        ->and($rows['Luis Pérez']['lead']['answered'])->toBeFalse()
        ->and($rows['Luis Pérez']['next_appointment_at'])->not->toBeNull();
    // Sin `services`, la fila de una tienda no carga leads ni citas.
    expect($this->actingAs($this->owner)->getJson($this->base)->json('data.0'))->not->toHaveKey('lead');

    $names = fn (string $q) => collect($this->actingAs($this->owner)->getJson($this->base.'?'.$q)->assertOk()->json('data'))->pluck('name')->all();
    expect($names('temperature=hot'))->toBe(['Luis Pérez'])
        ->and($names('temperature=cold'))->toBe([])
        ->and($names('consent=whatsapp'))->toBe(['Ana Ruiz'])
        ->and($names('sort=revenue'))->toBe(['Ana Ruiz', 'Luis Pérez']);
});

it('«Con WhatsApp» es quien tiene WhatsApp (teléfono o identidad de WhatsApp), aparte de quien aceptó promociones', function () {
    // Pedro dejó su teléfono pero no aceptó promociones; Marta solo escribió por la app de WhatsApp Business (BSUID).
    leadsRun($this, function () {
        Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Pedro', 'last_name' => 'Gómez', 'phone' => '+573001234567',
            'phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567'), 'last_seen_at' => now()->subDays(2)]);
        $marta = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Marta', 'last_name' => 'Díaz', 'last_seen_at' => now()->subDays(3)]);
        ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $marta->id, 'type' => 'wa_bsuid', 'value' => 'CO.123456789']);
        // Un navegador no dice nada del WhatsApp.
        ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->luis->id, 'type' => 'anonymous_id', 'value' => 'aid-luis-123456']);
    });

    $names = fn (string $q) => collect($this->actingAs($this->owner)->getJson($this->base.'?'.$q)->assertOk()->json('data'))->pluck('name')->all();
    expect($names('reach=whatsapp'))->toBe(['Pedro Gómez', 'Marta Díaz'])
        ->and($names('consent=whatsapp'))->toBe(['Ana Ruiz'])
        ->and($names('reach=email'))->toBe(['Ana Ruiz', 'Luis Pérez'])
        ->and($names('reach=whatsapp&consent=whatsapp'))->toBe([]);
    $this->actingAs($this->owner)->getJson($this->base.'?reach=sms')->assertUnprocessable()->assertJsonValidationErrors('reach');

    // La exportación y «Agregar a un grupo» usan el mismo filtro.
    $csv = $this->actingAs($this->owner)->get($this->base.'/export?all=1&reach=whatsapp')->assertOk()->streamedContent();
    expect($csv)->toContain('Pedro')->toContain('Marta')->not->toContain('Ana');
});

it('filtra por grupo de clientes y un grupo ajeno deja la lista vacía', function () {
    $segment = leadsRun($this, fn () => Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'VIP', 'kind' => Segment::KIND_STATIC, 'is_system' => false]));
    DB::table('segment_memberships')->insert(['segment_id' => $segment->id, 'contact_id' => $this->luis->id, 'workspace_id' => $this->ws->id, 'entered_at' => now()]);
    $this->actingAs($this->owner)->getJson($this->base.'?segment='.$segment->publicId())->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Luis Pérez');

    $other = $this->workspaceFor($owner2 = $this->userWith2fa(), 'Otra');
    $theirs = app(CurrentWorkspace::class)->run($other, fn () => Segment::query()->create(['workspace_id' => $other->id, 'name' => 'Ajeno', 'kind' => Segment::KIND_STATIC, 'is_system' => false]));
    $this->actingAs($this->owner)->getJson($this->base.'?segment='.$theirs->publicId())->assertOk()->assertJsonPath('meta.total', 0);
});

it('agrega las personas elegidas a un grupo nuevo o a uno fijo existente, nunca a uno con condiciones', function () {
    $res = $this->actingAs($this->owner)->postJson($this->base.'/group', ['ids' => [$this->ana->publicId(), $this->luis->publicId()], 'name' => 'Para llamar'])
        ->assertOk()->assertJsonPath('added', 2)->assertJsonPath('segment.member_count', 2)->assertJsonPath('segment.kind', 'static');
    $segmentId = $res->json('segment.id');

    // Otra vez con una que ya estaba: solo entra la nueva.
    $carla = leadsContact($this, ['email' => 'carla@correo.co', 'first_name' => 'Carla']);
    $this->actingAs($this->owner)->postJson($this->base.'/group', ['ids' => [$this->ana->publicId(), $carla->publicId()], 'segment_id' => $segmentId])
        ->assertOk()->assertJsonPath('added', 1)->assertJsonPath('segment.member_count', 3);

    // «Todas las que cumplen los filtros».
    $this->actingAs($this->owner)->postJson($this->base.'/group', ['all' => true, 'city' => 'Cali', 'name' => 'Cali'])->assertOk()->assertJsonPath('added', 1);

    $dynamic = leadsRun($this, fn () => Segment::query()->where('is_system', true)->first());
    $this->actingAs($this->owner)->postJson($this->base.'/group', ['ids' => [$this->ana->publicId()], 'segment_id' => $dynamic?->publicId()])->assertUnprocessable()->assertJsonValidationErrors('segment_id');
    $this->actingAs($this->owner)->postJson($this->base.'/group', ['ids' => ['ct_NOEXISTE'], 'name' => 'Nadie'])->assertUnprocessable()->assertJsonValidationErrors('ids');
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'segment.members_added')->count())->toBe(1);

    // Ni el lector ni el agente arman grupos.
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->postJson($this->base.'/group', ['ids' => [$this->ana->publicId()], 'name' => 'X'])->assertForbidden();
});

it('exporta a CSV las elegidas o las que cumplen los filtros, con auditoría y solo con permiso', function () {
    $csv = $this->actingAs($this->owner)->get($this->base.'/export?all=1&consent=whatsapp')->assertOk()->streamedContent();
    expect($csv)->toContain('ana@ruizabogados.co')->not->toContain('luis@correo.co');
    $csv = $this->actingAs($this->owner)->get($this->base.'/export?ids[]='.$this->luis->publicId())->assertOk()->streamedContent();
    expect($csv)->toContain('luis@correo.co')->not->toContain('ana@ruizabogados.co');
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'contacts.exported')->count())->toBe(2);

    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($marketing)->get($this->base.'/export?all=1')->assertForbidden();
});

it('lo de servicios de una persona: leads con su etapa, citas (próximas primero), cotizaciones y totales', function () {
    leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'stage' => 'won', 'origin' => 'booking',
        'score' => 60, 'temperature' => 'warm', 'value_ws' => '1200000', 'won_at' => now()->subDays(3), 'score_reasons' => [], 'source' => [], 'last_activity_at' => now()]));
    $service = bookingService($this->ws);
    foreach ([[-10, 'completed'], [-5, 'no_show'], [3, 'booked']] as [$days, $status]) {
        leadsRun($this, fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'service_id' => $service->id,
            'starts_at' => now()->addDays($days), 'ends_at' => now()->addDays($days)->addHour(), 'status' => $status, 'channel' => 'page', 'manage_token' => Str::random(40)]));
    }

    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/services/contacts/{$this->ana->publicId()}")->assertOk()
        ->assertJsonPath('leads.0.stage_label', 'Ganado')->assertJsonPath('leads.0.stage_kind', 'won')
        ->assertJsonPath('appointments.0.status', 'booked')->assertJsonPath('appointments.0.service', 'Valoración inicial')
        ->assertJsonPath('totals.won_value', '1200000.00')->assertJsonPath('totals.appointments_completed', 1)
        ->assertJsonPath('totals.appointments_no_show', 1)->assertJsonPath('totals.appointments_upcoming', 1);
    expect($res->json('appointments'))->toHaveCount(3);

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("/api/w/{$this->ws->publicId()}/services/contacts/{$this->ana->publicId()}")->assertForbidden();
    // Una persona de otro espacio de trabajo no existe aquí.
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra');
    $stranger = app(CurrentWorkspace::class)->run($other, fn () => Contact::query()->create(['workspace_id' => $other->id, 'email' => 'x@y.co',
        'email_bidx' => BlindIndex::email($other->id, 'x@y.co')]));
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/services/contacts/{$stranger->publicId()}")->assertNotFound();
});

it('0.78.0: el archivo trae los campos propios, los permisos, el cumpleaños, el país y quién es', function () {
    leadsRun($this, function () {
        ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'talla', 'label' => 'Talla', 'type' => 'text', 'position' => 1]);
        $this->ana->forceFill(['birthday' => '1990-05-02', 'relationship' => 'supplier', 'custom_attributes' => ['talla' => '=M']])->save();
        DB::table('contact_consents')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $this->luis->id, 'channel' => 'email',
            'purpose' => 'marketing', 'status' => 'revoked', 'source' => 'unsubscribe', 'revoked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    });
    $csv = ltrim($this->actingAs($this->owner)->get($this->base.'/export?all=1')->assertOk()->streamedContent(), "\xEF\xBB\xBF");
    $lines = array_map(fn (string $l) => str_getcsv($l, ',', '"', ''), explode("\n", trim($csv)));
    $head = array_shift($lines);
    $rows = collect($lines)->map(fn (array $l) => array_combine($head, $l))->keyBy('nombre');
    expect($rows['Ana'])->toMatchArray(['pais' => 'CO', 'cumpleanos' => '1990-05-02', 'quien_es' => 'Proveedor', 'acepta_whatsapp' => 'sí', 'acepta_correo' => '', 'Talla' => "'=M"])
        ->and($rows['Luis'])->toMatchArray(['acepta_correo' => 'baja', 'acepta_whatsapp' => '', 'Talla' => '']);
});

it('0.78.0: pone y quita etiquetas a las elegidas o a todas las que cumplen los filtros, sin tocar las demás', function () {
    leadsRun($this, fn () => $this->ana->forceFill(['tags' => ['vip', 'mayorista']])->save());
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra');
    $theirs = app(CurrentWorkspace::class)->run($other, fn () => Contact::query()->create(['workspace_id' => $other->id, 'first_name' => 'Ajena']));
    $tags = fn (Contact $c): array => (array) (DB::table('contacts')->where('id', $c->id)->value('tags') !== null ? json_decode((string) DB::table('contacts')->where('id', $c->id)->value('tags'), true) : []);

    $this->actingAs($this->owner)->postJson($this->base.'/tags', ['ids' => [$this->ana->publicId(), $this->luis->publicId(), $theirs->publicId()], 'add' => [' navidad ', 'VIP'], 'remove' => ['Mayorista']])
        ->assertOk()->assertExactJson(['changed' => 2, 'selected' => 2, 'full' => 0]);
    expect($tags($this->ana))->toBe(['vip', 'navidad'])->and($tags($this->luis))->toBe(['navidad', 'VIP'])->and($tags($theirs))->toBe([]);

    // Con filtros, y repetirlo no cambia a nadie.
    $this->actingAs($this->owner)->postJson($this->base.'/tags', ['all' => true, 'city' => 'Cali', 'remove' => ['navidad']])->assertOk()->assertJsonPath('changed', 1);
    $this->actingAs($this->owner)->postJson($this->base.'/tags', ['all' => true, 'city' => 'Cali', 'remove' => ['navidad']])->assertOk()->assertJsonPath('changed', 0);
    expect($tags($this->luis))->toBe(['VIP'])->and($tags($this->ana))->toBe(['vip', 'navidad'])
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'contacts.tagged')->count())->toBe(2);

    $this->actingAs($this->owner)->postJson($this->base.'/tags', ['ids' => [$this->ana->publicId()]])->assertUnprocessable()->assertJsonValidationErrors('add');
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Viewer))->postJson($this->base.'/tags', ['ids' => [$this->ana->publicId()], 'add' => ['x']])->assertForbidden();
});

it('0.78.0: etiquetar en lote mete a las personas en los grupos que miran esa etiqueta', function () {
    $segment = leadsRun($this, fn () => Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Navidad', 'kind' => Segment::KIND_DYNAMIC, 'is_system' => false,
        'definition' => ['op' => 'and', 'conditions' => [['type' => 'attribute', 'field' => 'tags', 'operator' => 'contains_any', 'value' => ['navidad']]]]]));
    leadsRun($this, fn () => app(RecomputeSegment::class)->handle($segment, false));
    DependencyIndex::forget($this->ws->id);
    $this->actingAs($this->owner)->postJson($this->base.'/tags', ['ids' => [$this->ana->publicId()], 'add' => ['navidad']])->assertOk();
    expect(DB::table('segment_memberships')->where('segment_id', $segment->id)->pluck('contact_id')->all())->toBe([$this->ana->id]);
});
