<?php

use App\Analytics\Ch;
use App\Domain\Billing\Mail\PlatformAlertMail;
use App\Domain\Billing\Platform\InstallationDoctor;
use App\Ingest\IngestStream;
use App\Support\Monitor\SystemProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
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
    $this->minutes = function (int $n = 1): void {
        foreach (range(1, $n) as $_) {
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
