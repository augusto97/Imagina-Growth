<?php

use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Onboarding\Kits\KitCatalog;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Kits\Support\KitWorld;

uses(KitWorld::class);

/*
 * «Negocio listo por oficio» por la API del panel (0.89.0, docs/diseno/se-mantiene-solo.md §5): elegirlo, ver qué trae, aplicarlo y
 * deshacerlo, con lo que incluye el plan y lo que no le sirve a cada negocio.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    $this->kitWorld();
    $this->api = "/api/w/{$this->ws->publicId()}/onboarding/kits";
});

function kitPlan($test, string $plan): void
{
    DB::table('accounts')->where('id', $test->ws->account_id)->update(['plan_id' => $plan]);
    app(PlanResolver::class)->refresh($test->ws);
}

function kitPart(array $preview, string $key): ?array
{
    return collect($preview['parts'])->firstWhere('key', $key);
}

it('ofrece los oficios de su tipo de negocio y sugiere el que más se parece', function () {
    $list = $this->actingAs($this->owner)->getJson($this->api)->assertOk()->json();
    expect($list['applied'])->toBeNull()->and(collect($list['kits'])->sortByDesc('score')->first()['key'])->toBe('clinica_dental')
        ->and(collect($list['kits'])->firstWhere('key', 'clinica_dental'))->toMatchArray(['name' => 'Clínica dental', 'icon' => 'toothbrush', 'vertical' => 'health', 'fits' => true])
        ->and(collect($list['kits'])->where('fits', true)->pluck('vertical')->unique()->all())->toBe(['health']);

    // Dice para quién es y trae las palabras para buscarlo: las que lo sugieren, las que solo lo encuentran y las de su tipo de negocio.
    $dental = collect($list['kits'])->firstWhere('key', 'clinica_dental');
    expect($dental['examples'])->toContain('Odontología')->and($dental['words'])->toContain('odonto', 'dentista', 'muela')->and($dental['type'])->toBe('Salud y bienestar');

    // Con un nombre que no dice nada, no se sugiere ninguno.
    $this->ws->forceFill(['name' => 'Los Andes'])->save();
    expect(collect($this->actingAs($this->owner)->getJson($this->api)->json('kits'))->sum('score'))->toBe(0);
});

it('dice si al terminar se puede probar el agente, y si no, por qué', function (bool $ai, string $plan, bool $on, array $expected) {
    if ($ai) {
        FakeAiGateway::install();
    }
    kitPlan($this, $plan);
    $this->inWs(fn () => AgentSettings::current($this->ws->id)->fill(['workspace_id' => $this->ws->id, 'enabled' => $on])->save());
    expect($this->actingAs($this->owner)->getJson("{$this->api}/clinica_dental")->json('try'))->toBe($expected);
})->with([
    'con la IA conectada' => [true, 'conversaciones', false, ['included' => true, 'available' => true, 'reason' => null, 'live' => false]],
    'con el agente ya atendiendo' => [true, 'conversaciones', true, ['included' => true, 'available' => true, 'reason' => null, 'live' => true]],
    'sin la IA' => [false, 'conversaciones', false, ['included' => true, 'available' => false, 'reason' => 'own_key', 'live' => false]],
    'sin el agente en el plan' => [true, 'diagnostico', false, ['included' => false, 'available' => false, 'reason' => null, 'live' => false]],
]);

it('mira el embudo y sus personas una sola vez', function () {
    $pipeline = LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Pacientes', 'is_default' => true, 'stages' => VerticalCatalog::stages('health')]);
    $contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001112233']);
    Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'pipeline_id' => $pipeline->id, 'stage' => 'contacted', 'origin' => 'manual']);
    DB::enableQueryLog();
    $preview = $this->actingAs($this->owner)->getJson("{$this->api}/clinica_dental")->assertOk()->json();
    $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();

    expect(kitPart($preview, 'pipeline'))->toMatchArray(['optional' => true])
        ->and(substr_count($queries, 'distinct `stage` from `leads`'))->toBe(1)
        ->and(substr_count($queries, 'from `lead_pipelines`'))->toBe(1);
});

it('muestra qué trae antes de aplicarlo, sin cambiar nada', function () {
    $before = $this->census();
    $preview = $this->actingAs($this->owner)->getJson("{$this->api}/clinica_dental")->assertOk()->json();

    expect($preview['kit'])->toMatchArray(['key' => 'clinica_dental', 'address' => 'tu'])->and($preview['kit']['practice'])->toHaveCount(4)
        ->and($preview['applied'])->toBeNull()->and($preview['other'])->toBeNull()->and($preview['blanks'])->toHaveCount(7)
        ->and(array_column($preview['parts'], 'key'))->toBe(['agent', 'procedures', 'faqs', 'pipeline', 'labels', 'fields', 'flows', 'templates', 'quick_replies', 'services', 'tests'])
        ->and(collect($preview['parts'])->pluck('group')->countBy()->all())->toBe(['agent' => 4, 'customers' => 3, 'messages' => 3, 'bookings' => 1]);
    $faq = collect(kitPart($preview, 'faqs')['items'])->firstWhere('title', '¿Cuánto cuesta una limpieza?');
    // Los espacios llegan con su clave: el panel los llena mientras la persona escribe.
    expect($faq)->toMatchArray(['state' => 'waiting', 'needs' => ['precios']])->and($faq['detail'][0]['text'])->toContain('[precios]');
    $template = collect(kitPart($preview, 'templates')['items'])->firstWhere('key', 'wa_gal_reminder');
    expect($template['detail'][1]['text'])->toContain('Ana')->toContain('Clínica Dental Sonrisas')->not->toContain('{{');
    expect($this->census())->toBe($before);
    $this->actingAs($this->owner)->getJson("{$this->api}/panaderia_lunar")->assertNotFound();
});

it('se aplica y se deshace desde el panel, y queda en el registro de actividad sin los datos', function () {
    $answers = self::DENTAL;
    $applied = $this->actingAs($this->owner)->postJson("{$this->api}/clinica_dental/apply", ['answers' => $answers, 'parts' => ['labels', 'faqs']])->assertOk()->json();
    expect($applied['done']['labels']['added'])->toBe(6)->and($applied['failed'])->toBe([])->and($applied['preview']['applied'])->toMatchArray(['kit' => 'clinica_dental', 'can_undo' => true])
        ->and(array_unique(array_column(kitPart($applied['preview'], 'labels')['items'], 'state')))->toBe(['have']);
    // La tarjeta de «Tu negocio» dice cuántos datos quedaron sin escribir.
    $this->actingAs($this->owner)->getJson($this->api)->assertJsonPath('applied.kit', 'clinica_dental')->assertJsonPath('applied.missing', count($this->kit()->blanks) - count($answers));

    $log = (string) DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'kit.applied')->value('changes');
    expect(json_decode($log, true))->toMatchArray(['kit' => 'clinica_dental', 'added' => ['labels' => 6, 'faqs' => 9]])->and($log)->not->toContain('Calle 10');
    // Lo que escribió la persona se guarda cifrado.
    expect((string) DB::table('business_kits')->value('answers'))->not->toContain('Calle 10');

    $undone = $this->actingAs($this->owner)->postJson("{$this->api}/clinica_dental/undo")->assertOk()->json();
    expect($undone['kept'])->toBe([])->and($undone['preview']['applied'])->toBeNull();
    $this->actingAs($this->owner)->postJson("{$this->api}/clinica_dental/undo")->assertUnprocessable()->assertJsonPath('message', 'Este oficio no está aplicado, así que no hay nada que deshacer.');
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'kit.undone')->count())->toBe(1);

    // En el registro se lee qué oficio fue y cuánto agregó o quitó: nada de «Personas quitadas».
    $lines = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/audit-logs")->assertOk()->json('data'))
        ->whereIn('action', ['kit.applied', 'kit.undone'])->mapWithKeys(fn (array $row): array => [$row['action'] => array_column($row['details'], 'value', 'label')]);
    expect($lines['kit.applied'])->toBe(['Oficio' => 'Clínica dental', 'Cosas agregadas' => '15'])
        ->and($lines['kit.undone'])->toBe(['Oficio' => 'Clínica dental', 'Cosas quitadas' => (string) $undone['removed']]);
});

it('rechaza lo que no es de ese oficio', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/clinica_dental/apply", ['parts' => ['todo']])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("{$this->api}/clinica_dental/apply", ['answers' => ['tallas' => 'M']])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("{$this->api}/clinica_dental/apply", ['answers' => ['pagos' => ['a']]])->assertUnprocessable();
});

it('solo lo ve y lo aplica quien administra el negocio', function () {
    foreach (array_filter(WorkspaceRole::cases(), fn (WorkspaceRole $r) => ! in_array($r, [WorkspaceRole::Owner, WorkspaceRole::Admin], true)) as $role) {
        $member = $this->addMember($this->ws, $role);
        $this->actingAs($member)->getJson($this->api)->assertForbidden();
        $this->actingAs($member)->getJson("{$this->api}/clinica_dental")->assertForbidden();
        $this->actingAs($member)->postJson("{$this->api}/clinica_dental/apply")->assertForbidden();
        $this->actingAs($member)->postJson("{$this->api}/clinica_dental/undo")->assertForbidden();
    }
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, twoFactor: true);
    $this->actingAs($admin)->postJson("{$this->api}/clinica_dental/apply", ['parts' => ['labels']])->assertOk();
});

it('sin la agenda ni los contactos de servicios en el plan, lo dice antes y no los crea', function () {
    kitPlan($this, 'inicio');
    $preview = $this->actingAs($this->owner)->getJson("{$this->api}/clinica_dental")->assertOk()->json();
    expect(kitPart($preview, 'services')['blocked'])->toContain('agenda de citas')->and(kitPart($preview, 'pipeline')['blocked'])->toContain('leads de servicios')->and(kitPart($preview, 'labels')['blocked'])->toBeNull();
    $flows = collect(kitPart($preview, 'flows')['items'])->keyBy('key');
    expect($flows['appointment_confirmation'])->toMatchArray(['state' => 'skip', 'reason' => 'Tu plan no incluye agenda de citas.'])
        ->and($flows['service_lead']['state'])->toBe('skip')->and($flows['periodic_service']['state'])->toBe('skip');

    $this->applyKit(self::DENTAL);
    expect($this->census())->toMatchArray(['services' => 0, 'pipelines' => 0, 'flows' => 0, 'labels' => 6, 'procedures' => 8]);
});

it('sin el agente en el plan, deja lo que sí puede usar', function () {
    kitPlan($this, 'diagnostico');
    $result = $this->applyKit(self::DENTAL);
    expect($result['failed'])->toBe([])->and(array_keys($result['done']))->toBe(['fields', 'flows', 'templates'])
        ->and($this->census())->toMatchArray(['procedures' => 0, 'faqs' => 0, 'questions' => 0, 'profile' => 0, 'labels' => 0, 'quick_replies' => 0, 'tests' => 0, 'fields' => 4, 'templates' => 4])
        ->and($this->agentDraft()->organizeRules()['fields']['enabled'])->toBeFalse();
});

it('usa las palabras del país del negocio', function (string $country, string $yes, string $no) {
    $this->ws->forceFill(['country' => $country])->save();
    $this->ws = $this->ws->fresh();
    $preview = json_encode($this->previewKit(), JSON_UNESCAPED_UNICODE);
    expect($preview)->toContain($yes)->not->toContain($no);
    $this->applyKit(self::DENTAL);
    expect($this->undoKit()['kept'])->toBe([]);
})->with([['MX', 'muela del juicio', 'EPS'], ['VE', '¿Atienden con mi seguro?', 'EPS']]);

it('las automatizaciones que ya hacen lo mismo no se repiten', function () {
    $raw = json_decode((string) file_get_contents(resource_path('kits/clinica_dental.json')), true);
    $raw['vertical'] = 'store';
    $raw['flows'] = ['abandoned_cart', 'post_purchase', 'winback'];
    $kit = KitCatalog::fromArray('tienda_prueba', $raw, 'CO');
    $this->inWs(fn () => Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Mis carritos', 'status' => 'active', 'template_key' => 'abandoned_checkout', 'trigger' => ['type' => 'event'], 'reentry_policy' => ['mode' => 'once'], 'holdout_pct' => 0]));
    $flows = collect(kitPart($this->previewKit($kit), 'flows')['items'])->keyBy('key');
    expect($flows['abandoned_cart'])->toMatchArray(['state' => 'skip', 'reason' => 'Ya tienes «Mis carritos», que hace lo mismo.'])->and($flows['winback']['state'])->toBe('new');

    // Con la web conectada y sin tienda, las de tienda no se crean.
    [$site] = $this->connectedSite($this->ws, 'clinica.co');
    $this->inWs(fn () => Site::query()->whereKey($site->id)->update(['platform' => 'wordpress']));
    $flows = collect(kitPart($this->previewKit($kit), 'flows')['items'])->keyBy('key');
    expect($flows['winback'])->toMatchArray(['state' => 'skip', 'reason' => 'Es para tiendas en línea y tu web no tiene una.']);
    $this->applyKit([], ['flows'], $kit);
    expect($this->census()['flows'])->toBe(1);
});

it('los servicios quedan sin precio y apagados, con su dirección en la página de reservas', function () {
    $this->applyKit(self::DENTAL);
    expect($this->inWs(fn () => BookingService::query()->orderBy('slug')->pluck('slug')->all()))->toBe(['blanqueamiento-dental', 'control-de-brackets', 'limpieza-dental', 'primera-cita-valoracion'])
        ->and($this->inWs(fn () => BookingService::query()->where('active', true)->orWhereNotNull('price')->count()))->toBe(0);
});
