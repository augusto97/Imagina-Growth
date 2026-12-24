<?php

use App\Analytics\Ch;
use App\Domain\Billing\Mail\PlatformAlertMail;
use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Sheets\Support\SheetsSetup;
use App\Ingest\IngestStream;
use App\Support\Monitor\SystemProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
 * Copias de seguridad, Horizon y colas (0.77.0, docs/despliegue.md §6): quienes administran la plataforma se enteran por correo una
 * vez por problema y otra al resolverse, y «Instalación» lo muestra. Los clientes nunca reciben estos avisos.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 15:00:00', 'UTC'));
    $this->stateDir = sys_get_temp_dir().'/igr-alerts-'.getmypid();
    File::ensureDirectoryExists($this->stateDir);
    config(['growth.state_path' => $this->stateDir, 'igr-monitor.max_queue_backlog' => 1000, 'igr-plans.invoices.platform_email' => null,
        'igr-monitor.heartbeats' => ['health' => null, 'streams' => null, 'queues' => null]]);
    Mail::fake();
    Http::fake();
    $this->admin = $this->userWith2fa(['is_platform_admin' => true, 'created_at' => now()->subMonth()]);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->probe = new class(app(Ch::class), app(IngestStream::class)) extends SystemProbe
    {
        public string $horizon = 'running';

        /** @var array<string, int>|null */
        public ?array $queues = ['default' => 5];

        public bool $mariadb = true;

        public bool $clickhouse = true;

        public int $late = 0;

        public int $memory = 10;

        public function dependencies(): array
        {
            return ['mariadb' => $this->mariadb, 'clickhouse' => $this->clickhouse, 'redis' => true];
        }

        public function streams(): ?array
        {
            return [['shard' => 0, 'length' => 1, 'pending' => 0, 'lag' => 0, 'oldest_seconds' => $this->late]];
        }

        public function queueMemory(): ?array
        {
            return ['used_mb' => 1, 'max_mb' => 100, 'used_pct' => $this->memory];
        }

        public function horizon(): string
        {
            return $this->horizon;
        }

        public function queues(): ?array
        {
            return $this->queues;
        }
    };
    app()->instance(SystemProbe::class, $this->probe);
    $this->backup = function (bool $configured, ?string $lastGood = null, string $state = 'succeeded'): void {
        File::put($this->stateDir.'/backup-status.json', json_encode(['version' => 1, 'configured' => $configured]));
        foreach (['mariadb', 'clickhouse'] as $job) {
            File::put($this->stateDir."/backup-job-{$job}.json", json_encode(['job' => $job, 'state' => $state, 'last_success' => $lastGood !== null ? ['finished_at' => CarbonImmutable::parse($lastGood)->toIso8601ZuluString()] : null]));
        }
    };
    $this->scheduler = true; // las tareas programadas dan su señal de vida cada minuto
    $this->minutes = function (int $n = 1): void {
        foreach (range(1, $n) as $_) {
            if ($this->scheduler) {
                Cache::put(InstallationDoctor::SCHEDULER_HEARTBEAT, now()->getTimestamp(), 3600);
            }
            Artisan::call('growth:monitor', ['--ping' => true]);
            $this->travel(1)->minutes();
        }
    };
    $this->mails = fn (bool $solved) => Mail::sent(PlatformAlertMail::class, fn (PlatformAlertMail $m) => $m->solved === $solved)->count();
    $this->doctor = fn (): array => collect(app(InstallationDoctor::class)->run())->firstWhere('key', 'services.backups')->toArray();
    $this->alerts = fn () => $this->actingAs($this->admin)->getJson('/api/platform/overview')->assertOk()->json('alerts');
    ($this->backup)(true, '-10 hours');
});

afterEach(fn () => File::deleteDirectory($this->stateDir));

it('sin copias, o con la última buena de hace más de 48 horas, avisa una vez y otra cuando hay una nueva', function () {
    ($this->minutes)(2);
    expect(($this->mails)(false))->toBe(0)->and(($this->alerts)())->toBe([])->and(($this->doctor)()['status'])->toBe('ok');

    $this->travel(39)->hours(); // la última buena ya tiene 49 horas
    ($this->minutes)(3);
    expect(($this->mails)(false))->toBe(1)->and(($this->alerts)())->toHaveCount(1)->and(($this->alerts)()[0])->toMatchArray(['key' => 'backups', 'reason' => 'old', 'tab' => 'backups'])
        ->and(($this->doctor)())->toMatchArray(['status' => 'error', 'link' => 'pestana=backups']);
    Mail::assertSent(PlatformAlertMail::class, fn (PlatformAlertMail $m) => $m->hasTo($this->admin->email) && str_contains($m->render(), '17 de noviembre'));
    Mail::assertNotSent(PlatformAlertMail::class, fn (PlatformAlertMail $m) => $m->hasTo($this->owner->email));

    ($this->backup)(true, 'now');
    ($this->minutes)(3);
    expect(($this->mails)(true))->toBe(1)->and(($this->mails)(false))->toBe(1)->and(DB::table('platform_alerts')->count())->toBe(0)->and(($this->alerts)())->toBe([]);
});

it('sin copias configuradas lo dice como algo por hacer, no como una falla, y una que falló anoche es una advertencia sin correo', function () {
    ($this->backup)(false);
    ($this->minutes)(2);
    expect(($this->mails)(false))->toBe(0)->and(($this->alerts)())->toBe([])
        ->and(($this->doctor)())->toMatchArray(['status' => 'info', 'title' => 'Configura las copias de seguridad', 'link' => 'pestana=backups']);
    ($this->backup)(true, '-20 hours', 'failed');
    ($this->minutes)(1);
    expect(($this->doctor)()['status'])->toBe('warning')->and(($this->mails)(false))->toBe(0);
});

it('la alerta que quedó abierta por no tener copias se cierra sin mandar un correo', function () {
    ($this->backup)(false);
    DB::table('platform_alerts')->insert(['key' => 'backups', 'reason' => 'missing', 'since' => now()->subDays(3), 'notified_at' => now()->subDays(3)]);
    ($this->minutes)(1);
    expect(DB::table('platform_alerts')->count())->toBe(0)->and(($this->mails)(true))->toBe(0)->and(($this->mails)(false))->toBe(0);
});

it('recién configuradas y sin una copia buena se ve rojo, pero el correo espera dos días', function () {
    ($this->backup)(true);
    DB::table('users')->update(['created_at' => now()]);
    ($this->minutes)(2);
    expect(($this->mails)(false))->toBe(0)->and(($this->alerts)())->toHaveCount(1);
    $this->travel(48)->hours();
    ($this->minutes)(1);
    expect(($this->mails)(false))->toBe(1);
});

it('Horizon detenido avisa a los cinco minutos, no por reiniciarlo, y el correo no pasa por las colas', function () {
    $this->probe->horizon = 'inactive';
    ($this->minutes)(3);
    $this->probe->horizon = 'running';
    ($this->minutes)(1);
    expect(($this->mails)(false))->toBe(0)->and(($this->mails)(true))->toBe(0)->and(DB::table('platform_alerts')->count())->toBe(0);

    $this->probe->horizon = 'inactive';
    ($this->minutes)(8);
    expect(($this->mails)(false))->toBe(1);
    Mail::assertNothingQueued();
    $this->probe->horizon = 'running';
    ($this->minutes)(2);
    expect(($this->mails)(true))->toBe(1);
});

it('las colas atrasadas avisan a los 15 minutos y se resuelven al bajar de verdad; si Redis no contesta no se supone nada', function () {
    $this->probe->queues = ['default' => 1200];
    ($this->minutes)(18);
    expect(($this->mails)(false))->toBe(1);
    $this->probe->queues = ['default' => 900]; // alrededor del tope: todavía no
    ($this->minutes)(2);
    $this->probe->queues = null;
    ($this->minutes)(2);
    expect(($this->mails)(true))->toBe(0);
    $this->probe->queues = ['default' => 100];
    ($this->minutes)(2);
    expect(($this->mails)(true))->toBe(1);
});

it('medir a mano no escribe a nadie, y el resumen de la plataforma es solo de quien la administra', function () {
    ($this->backup)(false);
    Artisan::call('growth:monitor');
    expect(($this->mails)(false))->toBe(0);
    $this->actingAs($this->owner)->getJson('/api/platform/overview')->assertForbidden();
});

// 0.84.0: las llaves de los datos en las copias (BackupHealth::keys, infra/tests/backup/run.sh).
it('avisa si la prueba semanal descubre que la copia no se podría leer, y dice cuándo se pudo por última vez', function () {
    $job = fn (string $name, string $state, ?string $keys, string $at = '-10 hours', ?string $code = null) => File::put($this->stateDir."/backup-job-{$name}.json", json_encode([
        'job' => $name, 'state' => $state, 'code' => $code, 'keys' => $keys === null ? null : ['state' => $keys],
        'last_success' => ['finished_at' => CarbonImmutable::parse($at)->toIso8601ZuluString(), 'keys' => ['state' => $name === 'verify' ? 'readable' : 'saved']],
    ]));
    File::put($this->stateDir.'/backup-status.json', json_encode(['version' => 1, 'configured' => true, 'managed' => true, 'encrypted' => true]));
    $job('mariadb', 'succeeded', 'saved');
    $job('clickhouse', 'succeeded', null);
    $job('verify', 'succeeded', 'readable', '2026-11-15 05:10:00');

    ($this->minutes)(1);
    expect(($this->alerts)())->toBe([])
        ->and(($this->doctor)()['status'])->toBe('ok')
        ->and(($this->doctor)()['detail'])->toContain('15 de noviembre');

    $job('verify', 'failed', 'mismatch', '2026-11-08 05:10:00', 'keys_mismatch');
    ($this->minutes)(2);
    expect(($this->mails)(false))->toBe(1)
        ->and(($this->alerts)()[0])->toMatchArray(['key' => 'backups', 'reason' => 'unreadable', 'tab' => 'backups'])
        ->and(($this->doctor)()['status'])->toBe('error')
        ->and(($this->doctor)()['title'])->toContain('no se podrían leer');
});

it('si el destino no va cifrado, «Instalación» dice que faltan las llaves, sin punto rojo ni correo', function () {
    File::put($this->stateDir.'/backup-status.json', json_encode(['version' => 1, 'configured' => true, 'managed' => false, 'manual_remote' => 'caja:growth', 'encrypted' => false]));

    ($this->minutes)(1);
    expect(($this->alerts)())->toBe([])->and(($this->mails)(false))->toBe(0)
        ->and(($this->doctor)())->toMatchArray(['status' => 'warning', 'link' => 'pestana=backups'])
        ->and(($this->doctor)()['title'])->toContain('llaves');
});

it('si las tareas programadas se detienen, avisa en minutos y otra vez cuando vuelven', function () {
    ($this->minutes)(2);
    expect(($this->alerts)())->toBe([]);
    $this->scheduler = false;
    ($this->minutes)(4); // un tropiezo de minutos no es un problema
    expect(($this->mails)(false))->toBe(0);
    ($this->minutes)(6);
    expect(($this->mails)(false))->toBe(1)->and(($this->alerts)()[0])->toMatchArray(['key' => 'scheduler', 'tab' => 'doctor']);
    Mail::assertSent(PlatformAlertMail::class, fn (PlatformAlertMail $m) => str_contains($m->render(), 'growth-scheduler'));
    $this->travel(2)->hours(); // la señal también vence en la caché: sigue detenido
    ($this->minutes)(1);
    expect(($this->mails)(false))->toBe(1)->and(($this->mails)(true))->toBe(0);

    $this->scheduler = true;
    ($this->minutes)(2);
    expect(($this->mails)(true))->toBe(1)->and(($this->alerts)())->toBe([]);
});

it('la base de los eventos caída y la entrada de datos atrasada o casi llena también avisan', function () {
    $this->probe->clickhouse = false;
    ($this->minutes)(8);
    expect(($this->mails)(false))->toBe(1)->and(array_column(($this->alerts)(), 'key'))->toBe(['clickhouse']);
    $this->probe->clickhouse = true;
    ($this->minutes)(2);
    expect(($this->mails)(true))->toBe(1);

    $this->probe->late = 600; // el evento más viejo lleva diez minutos esperando
    ($this->minutes)(10);
    expect(($this->mails)(false))->toBe(1);
    ($this->minutes)(8);
    expect(($this->mails)(false))->toBe(2)->and(($this->alerts)()[0])->toMatchArray(['key' => 'ingest', 'reason' => 'late']);
    $this->probe->late = 100; // alrededor del tope: todavía no
    ($this->minutes)(2);
    expect(($this->mails)(true))->toBe(1);
    $this->probe->late = 0;
    ($this->minutes)(2);
    expect(($this->mails)(true))->toBe(2);

    $this->probe->memory = 95;
    ($this->minutes)(17);
    expect(($this->alerts)()[0])->toMatchArray(['key' => 'ingest', 'reason' => 'full'])->and(($this->mails)(false))->toBe(3);
});

it('si falta activar la API de Google Sheets le avisa a la plataforma, con el enlace a los pasos, y se cierra solo (0.90.0)', function () {
    SheetsSetup::missing();
    ($this->minutes)(8);
    expect(($this->mails)(false))->toBe(1)->and(($this->alerts)()[0])->toMatchArray(['key' => 'sheets', 'reason' => 'off']);
    Mail::assertSent(PlatformAlertMail::class, fn (PlatformAlertMail $m) => $m->hasTo($this->admin->email) && str_contains($m->render(), 'Google Sheets API') && str_contains($m->render(), 'pestana=ajustes&amp;seccion=google'));
    // «Lo que está fallando», en Instalación, lleva a donde se arregla.
    expect(collect($this->actingAs($this->admin)->getJson('/api/platform/doctor')->assertOk()->json('issues'))->firstWhere('key', 'server:sheets')['link'])->toBe('pestana=ajustes&seccion=google');

    // La activaron: la primera hoja que se escribe lo confirma.
    SheetsSetup::works();
    ($this->minutes)(3);
    expect(($this->mails)(true))->toBe(1)->and(($this->alerts)())->toBe([]);
    Mail::assertNotSent(PlatformAlertMail::class, fn (PlatformAlertMail $m) => $m->hasTo($this->owner->email));
});

it('sin la base de datos el aviso sale igual, con lo que se recordaba, y dice cuándo vuelve', function () {
    ($this->minutes)(2);
    $this->probe->mariadb = false;
    DB::connection()->beforeExecuting(function (): void {
        if (! $this->probe->mariadb) {
            throw new RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
        }
    });
    ($this->minutes)(3); // reiniciarla no es un problema
    expect(($this->mails)(false))->toBe(0);
    ($this->minutes)(5);
    expect(($this->mails)(false))->toBe(1);
    Mail::assertSent(PlatformAlertMail::class, fn (PlatformAlertMail $m) => $m->key === 'database' && $m->hasTo($this->admin->email) && str_contains($m->render(), 'mariadb'));

    $this->probe->mariadb = true;
    ($this->minutes)(2);
    expect(($this->mails)(true))->toBe(1)->and(($this->mails)(false))->toBe(1);
});
