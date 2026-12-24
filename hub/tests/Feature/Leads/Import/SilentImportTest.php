<?php

use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Segments\Actions\EvaluateContactSegments;
use App\Domain\Segments\Actions\RecomputeSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Services\Leads\Import\Jobs\BringLeads;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\AccountType;
use App\Ingest\IngestStream;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../LeadsHelpers.php';
require_once __DIR__.'/ImportFiles.php';
require_once __DIR__.'/ImportRuns.php';
require_once __DIR__.'/ImportFigures.php';

/*
 * Traer el embudo de otro programa no despierta a nadie (0.92.0): ni un aviso, ni una bienvenida, ni una automatización, ni un webhook, ni
 * una conversión, ni un punto, ni una tarea vencida; y ninguna cifra cambia. Se prueba trayendo un archivo de verdad y mirando todas las
 * tablas, la cola, los eventos y las llamadas afuera. Quién escucha y por qué no se entera está en `SilenceInventoryTest`.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:30', 'America/Bogota'));
    Storage::fake('local');
    leadsSetUp($this);
    FakeAiGateway::install();
    $this->push = FakePushNotifier::install();
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
});

/** Un embudo con todo lo que podría despertar a alguien: ganadas de este mes, tareas de hace un año, cumpleaños, etiquetas y una persona que ya estaba. */
function noisyFile(): array
{
    return [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Correo' => 'ana@ruizabogados.co', 'Etapa' => 'Cotizado', 'Valor' => '5.000.000', 'Fecha' => '02/11/2026', 'Próximo paso' => 'Llamar', 'Próximo contacto' => '15/11/2025', 'Etiquetas' => 'vip', 'Asesor' => 'Dueña'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '3109876543', 'Correo' => 'luis@ejemplo.co', 'Etapa' => 'Ganado', 'Valor' => '4.000.000', 'Fecha' => '02/11/2026', 'Fecha de cierre' => '16/11/2026', 'Etiquetas' => 'vip', 'Asesor' => 'Dueña'],
        ['Nombre' => 'Marta León', 'Celular' => '3201112233', 'Correo' => '', 'Etapa' => 'Perdido', 'Valor' => '3.000.000', 'Fecha' => '02/10/2026', 'Fecha de cierre' => '17/11/2026', 'Motivo de pérdida' => 'Precio', 'Etiquetas' => 'vip'],
        ['Nombre' => 'Eva Mora', 'Celular' => '3202223344', 'Correo' => 'eva@ejemplo.co', 'Etapa' => 'Nuevo', 'Valor' => '2.000.000', 'Fecha' => '10/01/2025', 'Próximo paso' => 'Visitar', 'Próximo contacto' => '20/11/2026', 'Etiquetas' => 'vip', 'Asesor' => 'Dueña'],
        ['Nombre' => 'Rosa Paz', 'Celular' => '3203334455', 'Correo' => '', 'Etapa' => 'Ganado', 'Valor' => '1.000.000', 'Fecha' => '10/01/2024', 'Fecha de cierre' => '20/02/2024', 'Etiquetas' => 'vip'],
    ];
}

/** @return array<string, int> cuántas filas tiene cada tabla */
function tableCounts(): array
{
    $counts = [];
    foreach (DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'") as $row) {
        $counts[$row->t] = DB::table($row->t)->count();
    }

    return $counts;
}

/** @return list<string> las automatizaciones, los mensajes, los avisos y todo lo que podría haber salido */
function tablesThatGrew(array $before): array
{
    return array_keys(array_filter(tableCounts(), fn (int $n, string $table) => $n !== ($before[$table] ?? 0), ARRAY_FILTER_USE_BOTH));
}

it('solo escribe sus tablas: no encola, no emite, no llama afuera y no avisa', function () {
    leadsContact($this);
    $import = importDraft($this, noisyFile());
    leadsRun($this, fn () => $import->forceFill(['status' => 'queued'])->save());
    $events = fn () => (int) $this->chRows($this->ws, 'SELECT count() AS n FROM events WHERE workspace_id = {workspace_id:UInt32}')[0]['n'];
    $stream = fn () => app(IngestStream::class)->connection()->command('dbsize');
    [$tables, $clickhouse, $redis] = [tableCounts(), $events(), $stream()];
    $heard = [];
    Event::listen('*', function (string $name) use (&$heard) {
        $heard[] = $name;
    });
    Http::fake(fn () => null); // deja pasar y anota: ClickHouse también se consulta por HTTP
    Queue::fake();
    Mail::fake();
    Notification::fake();
    leadsRun($this, fn () => app()->call([new BringLeads($this->ws->id, $import->id), 'handle']));

    Http::assertNothingSent();
    expect(leadsRun($this, fn () => $import->fresh())->status)->toBe('completed')->and(leadsAll($this))->toHaveCount(5);
    expect(tablesThatGrew($tables))->toEqualCanonicalizing(['contacts', 'contact_identities', 'leads', 'lead_activities', 'lead_import_rows', 'audit_logs']);
    // Lo único que se oye es a Laravel guardando.
    expect(array_values(array_unique(array_filter($heard, fn (string $name) => preg_match('~^(eloquent\.|Illuminate\\\\(Database|Cache|Redis|Foundation\\\\Http)\\\\|composing|creating)~', $name) !== 1))))->toBe([]);
    expect($events())->toBe($clickhouse)->and($stream())->toBe($redis);
    Queue::assertNothingPushed();
    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
    expect($this->push->sent)->toBe([]);
});

it('ninguna cifra del negocio cambia', function () {
    $this->ws->account->forceFill(['type' => AccountType::Agency])->save();
    DB::table('account_user')->updateOrInsert(['account_id' => $this->ws->account_id, 'user_id' => $this->owner->id], ['role' => 'agency_owner']);
    leadsRow($this, ['origin' => 'form', 'source' => ['channel' => 'paid_google'], 'stage' => 'won', 'value_ws' => 800000, 'won_at' => now()->subDay(), 'first_response_at' => now()->subDays(2), 'created_at' => now()->subDays(3), 'owner_id' => $this->owner->id]);
    figuresAll($this);
    $before = figuresAll($this);

    $import = importBring($this, importDraft($this, noisyFile()));
    expect($import->totals)->toMatchArray(['open' => 2, 'won' => 2, 'lost' => 1]);

    expect(figuresChanged($before, figuresAll($this)))->toBe([]);
});

it('lo que corre por la noche y a la mañana siguiente tampoco despierta a nadie', function () {
    leadsContact($this, ['last_seen_at' => now()->subDays(40)]);
    importBring($this, importDraft($this, noisyFile()));
    $tables = tableCounts();
    foreach (['2026-11-19 02:30', '2026-11-19 08:05', '2026-11-19 20:00'] as $time) {
        $this->travelTo(CarbonImmutable::parse($time, 'America/Bogota'));
        foreach (['igr:segments:recompute --all', 'igr:flows:date-triggers', 'igr:flows:tick', 'igr:leads:decay', 'igr:leads:morning-digest', 'igr:home:daily-summary', 'igr:nightly', 'igr:loyalty:nightly', 'igr:campaigns:tick', 'igr:reviews:send', 'igr:watches:notify'] as $command) {
            expect(Artisan::call($command))->toBe(0, $command.': '.Artisan::output());
        }
    }
    // Lo que la noche escribe siempre, con o sin importación: la membresía de los grupos, las plantillas de fábrica, las fechas comerciales y la marca de que ya miró a quién avisarle.
    expect(array_values(array_diff(tablesThatGrew($tables), ['segment_memberships', 'segment_daily_counts', 'templates', 'features', 'prediction_runs', 'insights', 'home_brief_notices'])))->toBe([])
        ->and(DB::table('insights')->distinct()->pluck('detector_key')->all())->toBe(['commercial_moment'])->and(DB::table('home_brief_notices')->whereNotNull('sent_at')->count())->toBe(0);
    expect($this->push->sent)->toBe([]);
});

it('entran a sus grupos sin disparar automatizaciones, y desde que quedan asentados cuentan como cualquiera', function () {
    config(['igr.segments.compute_after_setup' => true]);
    $vip = leadsRun($this, fn () => Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'VIP', 'kind' => Segment::KIND_DYNAMIC, 'last_computed_at' => now(),
        'definition' => ['op' => 'and', 'conditions' => [['type' => 'attribute', 'field' => 'tags', 'operator' => 'contains_any', 'value' => ['vip']]]]]));
    $ana = leadsContact($this); // ya estaba, y el archivo le pone la etiqueta
    importBring($this, importDraft($this, noisyFile()));
    $members = fn () => DB::table('segment_memberships')->where('segment_id', $vip->id)->count();

    expect($members())->toBe(5)->and(leadsHubEvents($this, 'segment.entered'))->toBe([]);

    // A mitad de camino, el recálculo de la noche y el de cada persona los encuentran y se callan.
    DB::table('segment_memberships')->where('segment_id', $vip->id)->delete();
    DB::table('lead_imports')->update(['settled_at' => null]);
    leadsRun($this, fn () => app(EvaluateContactSegments::class)->handle($ana->id));
    leadsRun($this, fn () => app(RecomputeSegment::class)->handle($vip->fresh()));
    expect($members())->toBe(5)->and(leadsHubEvents($this, 'segment.entered'))->toBe([]);

    // Alguien que no vino en el archivo sí avisa, aunque se esté trayendo uno.
    leadsContact($this, ['first_name' => 'Nora', 'email' => 'nora@ejemplo.co', 'tags' => ['vip']]);
    leadsRun($this, fn () => app(RecomputeSegment::class)->handle($vip->fresh()));
    expect(leadsHubEvents($this, 'segment.entered'))->toHaveCount(1);

    // Y ya asentados, salir o entrar por algo que pasa aquí avisa como siempre.
    DB::table('lead_imports')->update(['settled_at' => now()]);
    leadsRun($this, fn () => $ana->fresh()->update(['tags' => []]));
    leadsRun($this, fn () => app(EvaluateContactSegments::class)->handle($ana->id));
    expect(leadsHubEvents($this, 'segment.exited'))->toHaveCount(1);
});

it('la primera vez que escriben aquí no salen como un contacto nuevo por los webhooks', function () {
    importBring($this, importDraft($this, noisyFile()));
    $id = DB::table('contact_identities')->where('value', BlindIndex::phone($this->ws->id, '+573202223344'))->value('contact_id');

    expect(Cache::has('webhooks:contact_created:'.$id))->toBeTrue();
});

it('ninguna tarea vencida llega a «Para hoy»: solo lo que toca de aquí en adelante', function () {
    importBring($this, importDraft($this, noisyFile()));
    $base = '/api/w/'.$this->ws->publicId().'/leads/today';
    expect($this->actingAs($this->owner)->getJson($base)->assertOk()->json('counts.overdue') ?? 0)->toBe(0);

    $steps = leadsRun($this, fn () => Lead::query()->whereNotNull('next_step_at')->pluck('next_step_at')->map->toDateString()->all());
    expect($steps)->toBe(['2026-11-20']);
});
