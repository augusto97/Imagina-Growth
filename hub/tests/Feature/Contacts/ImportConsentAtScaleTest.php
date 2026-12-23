<?php

use App\Analytics\Ch;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Jobs\DeclareHistoryConsent;
use App\Domain\Contacts\Jobs\ImportContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactImport;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Segments\Jobs\RecomputeSegmentJob;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Support\DependencyIndex;
use App\Ingest\HubEventWriter;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

/*
 * Una lista grande con el permiso declarado (0.84.0, K12 y K13): nadie entra a una automatización por la importación, los
 * eventos del permiso se escriben juntos (uno por uno, iba 34 veces más lento) y «Declarar el permiso del historial» sigue
 * por tramos hasta terminar o dice que se detuvo.
 */

beforeEach(function () {
    $this->flowWorld();
    Storage::fake('local');
    config(['igr.segments.compute_after_setup' => true]);
    $this->declared = ['channels' => ['whatsapp', 'email'], 'source' => 'Formulario de la tienda', 'legal_basis' => 'online_form', 'date' => now()->subMonth()->toDateString()];
});

function scaleIn($test, Closure $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

/** Cuenta las escrituras en ClickHouse sin dejar de escribir. */
function scaleWrites(): ArrayObject
{
    $sizes = new ArrayObject;
    app()->instance(HubEventWriter::class, new class(app(Ch::class), $sizes) extends HubEventWriter
    {
        public function __construct(Ch $ch, private readonly ArrayObject $sizes)
        {
            parent::__construct($ch);
        }

        public function write(array $rows): void
        {
            $this->sizes->append(count($rows));
            parent::write($rows);
        }
    });

    return $sizes;
}

function scaleFlow($test, string $name, array $trigger): Flow
{
    return scaleIn($test, function () use ($name, $trigger) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => $name, 'trigger' => $trigger, 'reentry_policy' => ['mode' => 'once'], 'graph' => ['nodes' => [
            ['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w', 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => 1, 'unit' => 'hours']]], ['id' => 'x', 'type' => 'exit', 'config' => []]],
            'edges' => [['from' => 'trigger', 'to' => 'w'], ['from' => 'w', 'to' => 'x']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
}

/** Un grupo «Acepta WhatsApp» ya calculado y dos automatizaciones encendidas: al dar el permiso y al entrar al grupo. */
function scaleAutomations($test): Segment
{
    $segment = scaleIn($test, fn () => Segment::query()->create(['workspace_id' => $test->ws->id, 'name' => 'Acepta WhatsApp', 'kind' => Segment::KIND_DYNAMIC, 'last_computed_at' => now(),
        'definition' => ['op' => 'and', 'conditions' => [['type' => 'consent', 'channel' => 'whatsapp', 'purpose' => 'marketing', 'status' => 'granted']]]]));
    DB::table('segment_memberships')->insert(['segment_id' => $segment->id, 'contact_id' => $test->contact->id, 'workspace_id' => $test->ws->id, 'entered_at' => now()]);
    DependencyIndex::forget($test->ws->id);
    scaleFlow($test, 'Dio permiso', ['type' => 'event', 'event' => 'consent.granted', 'filters' => []]);
    scaleFlow($test, 'Entró al grupo', ['type' => 'segment', 'on' => 'entered', 'segment_id' => $segment->publicId()]);

    return $segment;
}

function scaleCsv($test, int $rows, ?string $broken = null): ContactImport
{
    $csv = "Nombre,Celular,Correo\n";
    for ($i = 0; $i < $rows; $i++) {
        $csv .= 'Persona'.$i.',300'.str_pad((string) (2000000 + $i), 7, '0', STR_PAD_LEFT).",p{$i}@ejemplo.com\n";
    }
    Storage::disk('local')->put('x.enc', Crypt::encryptString($csv));

    return scaleIn($test, fn () => ContactImport::query()->create(['workspace_id' => $test->ws->id, 'user_id' => $test->owner->id, 'filename' => 'c.csv', 'status' => 'queued', 'path' => 'x.enc',
        'mapping' => ['Nombre' => 'first_name', 'Celular' => 'phone', 'Correo' => 'email'], 'consent' => $test->declared]));
}

/** Personas del historial que importó el plugin, con su pedido en la analítica. */
function scaleHistory($test, int $people): ContactImport
{
    return scaleIn($test, function () use ($test, $people) {
        $rows = [];
        for ($i = 0; $i < $people; $i++) {
            $phone = '+57310'.(2000000 + $i);
            $id = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'H'.$i, 'phone' => $phone, 'phone_bidx' => BlindIndex::phone($test->ws->id, $phone),
                'email' => "h{$i}@ejemplo.com", 'email_bidx' => BlindIndex::email($test->ws->id, "h{$i}@ejemplo.com")])->id;
            $rows[] = ['workspace_id' => $test->ws->ch_id, 'site_id' => $test->site->refresh()->ch_id, 'event_id' => (string) Str::uuid7(), 'event' => 'order.created', 'source_type' => 'import',
                'contact_id' => $id, 'occurred_at' => now()->format('Y-m-d H:i:s.v'), 'received_at' => now()->format('Y-m-d H:i:s.v')];
        }
        app(Ch::class)->insert('events', $rows);

        return ContactImport::query()->create(['workspace_id' => $test->ws->id, 'user_id' => $test->owner->id, 'kind' => 'history', 'site_id' => $test->site->id, 'filename' => 'tienda.co',
            'mapping' => [], 'status' => 'queued', 'consent' => $test->declared]);
    });
}

function scaleRun($test, object $job): void
{
    scaleIn($test, fn () => app()->call([$job, 'handle']));
}

/** @return array{int, int} permisos en la base y sus eventos en la analítica */
function scaleGranted($test): array
{
    return [scaleIn($test, fn () => ContactConsent::query()->where('source', 'import')->where('status', 'granted')->count()),
        (int) ($test->chRows($test->ws, "SELECT count() AS n FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'consent.granted'")[0]['n'] ?? 0)];
}

it('importar una lista con permiso no mete a nadie a una automatización, y el grupo queda al día', function () {
    $segment = scaleAutomations($this);
    $import = scaleCsv($this, 40);
    scaleRun($this, new ImportContacts($this->ws->id, $import->id));

    expect($import->refresh()->totals)->toMatchArray(['created' => 40, 'consents' => 80])
        ->and(scaleIn($this, fn () => FlowRun::query()->count()))->toBe(0)
        ->and($segment->refresh()->member_count)->toBe(41)
        ->and(scaleGranted($this))->toBe([80, 80]);
});

it('declarar el permiso del historial tampoco', function () {
    $segment = scaleAutomations($this);
    $import = scaleHistory($this, 30);
    scaleRun($this, new DeclareHistoryConsent($this->ws->id, $import->id));

    expect($import->refresh()->totals)->toMatchArray(['rows' => 30, 'consents' => 60])->and($import->status)->toBe('completed')
        ->and(scaleIn($this, fn () => FlowRun::query()->count()))->toBe(0)
        ->and($segment->refresh()->member_count)->toBe(31)
        ->and(scaleGranted($this))->toBe([60, 60]);
});

it('los eventos del permiso se escriben juntos, no uno por uno', function () {
    $writes = scaleWrites();
    $import = scaleCsv($this, 200);
    $n = 0;
    DB::listen(function () use (&$n) {
        $n++;
    });
    $t = microtime(true);
    scaleRun($this, new ImportContacts($this->ws->id, $import->id));
    $csv = microtime(true) - $t;
    expect($writes->getArrayCopy())->toBe([400])->and($import->refresh()->totals['consents'])->toBe(400)->and($n / 200)->toBeLessThan(20);

    $writes->exchangeArray([]);
    $history = scaleHistory($this, 150);
    $n = 0;
    $t = microtime(true);
    scaleRun($this, new DeclareHistoryConsent($this->ws->id, $history->id));
    $s = microtime(true) - $t;
    expect($writes->getArrayCopy())->toBe([300])->and($history->refresh()->totals['consents'])->toBe(300)->and($n / 150)->toBeLessThan(10);
    if (getenv('IGR_MEDIR')) {
        fwrite(STDERR, sprintf("\nCSV con permiso: %.1f s, %.0f filas/s · historial: 300 permisos en %.1f s, %.0f personas/s, %.1f consultas por persona\n", $csv, 200 / $csv, $s, 150 / $s, $n / 150));
    }
});

it('una fila que la base no acepta no deja sin evento a las demás', function () {
    $import = scaleCsv($this, 5);
    // El lote falla y se guarda fila por fila.
    $failed = false;
    Contact::creating(function (Contact $c) use (&$failed) {
        if ($c->first_name === 'Persona2' && ($failed = true)) {
            throw new RuntimeException('no cabe');
        }
    });
    scaleRun($this, new ImportContacts($this->ws->id, $import->id));

    expect($failed)->toBeTrue()->and($import->refresh()->totals)->toMatchArray(['created' => 4, 'invalid' => 1, 'consents' => 8])
        ->and(scaleGranted($this))->toBe([8, 8]);
});

it('el permiso del historial sigue por tramos hasta terminar, sin repetir a nadie', function () {
    $import = scaleHistory($this, 25);
    Queue::fake([DeclareHistoryConsent::class]);
    scaleRun($this, new DeclareHistoryConsent($this->ws->id, $import->id, budget: 0, chunk: 10));
    expect($import->refresh()->status)->toBe('running')->and($import->totals)->toMatchArray(['rows' => 25, 'updated' => 10, 'consents' => 20]);

    foreach (range(1, 3) as $round) {
        $next = Queue::pushed(DeclareHistoryConsent::class)->last();
        expect(Queue::pushed(DeclareHistoryConsent::class))->toHaveCount(min($round, 2));
        if ($round <= 2) {
            scaleRun($this, $next);
        }
    }
    expect($import->refresh()->status)->toBe('completed')->and($import->totals)->toMatchArray(['rows' => 25, 'updated' => 25, 'skipped' => 0, 'consents' => 50])
        ->and(scaleGranted($this))->toBe([50, 50]);
});

it('si el trabajo se corta, la declaración no se queda «En curso» y se puede repetir', function () {
    $import = scaleHistory($this, 4);
    $import->forceFill(['status' => 'running', 'totals' => ['rows' => 4, 'created' => 0, 'updated' => 1, 'skipped' => 0, 'invalid' => 0, 'consents' => 2]])->save();
    (new DeclareHistoryConsent($this->ws->id, $import->id))->failed(new RuntimeException('se acabó el tiempo'));

    expect($import->refresh()->status)->toBe('failed')->and($import->finished_at)->not->toBeNull()->and($import->totals['updated'])->toBe(1)
        ->and($import->errors[0])->toMatchArray(['kind' => 'stopped'])->and($import->errors[0]['message'])->toContain('lo que ya quedó registrado no se repite');
    // Un trabajo viejo que vuelve de la cola no la reabre.
    scaleRun($this, new DeclareHistoryConsent($this->ws->id, $import->id));
    expect($import->refresh()->status)->toBe('failed');
});

it('si un grupo ya tenía un cálculo esperando en la cola, ese tampoco mete a los importados', function () {
    $segment = scaleAutomations($this);
    Queue::fake([RecomputeSegmentJob::class]);
    // Alguien tocó «Recalcular» mientras corría la importación: el cálculo sin avisos no cabe en la cola (uno por grupo).
    RecomputeSegmentJob::dispatch($this->ws->id, $segment->id);
    $import = scaleCsv($this, 12);
    scaleRun($this, new ImportContacts($this->ws->id, $import->id));
    app(CacheFactory::class)->store()->lock('laravel_unique_job:'.RecomputeSegmentJob::class.':'.$segment->id)->forceRelease();

    foreach (Queue::pushed(RecomputeSegmentJob::class) as $job) {
        scaleRun($this, $job);
    }
    expect($segment->refresh()->member_count)->toBe(13)->and(scaleIn($this, fn () => FlowRun::query()->count()))->toBe(0);
});
