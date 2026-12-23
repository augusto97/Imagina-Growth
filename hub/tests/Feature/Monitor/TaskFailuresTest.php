<?php

declare(strict_types=1);

use App\Domain\Billing\Mail\PlatformAlertMail;
use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Console\KeepGoing;
use App\Support\Monitor\TaskFailures;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
 * Una tarea que falla en cada vuelta (0.84.0, docs/despliegue.md §6): entera (el programador lo dice) o en un negocio
 * (`KeepGoing`, que sigue con los demás). La plataforma ve cuál, en qué negocio y desde cuándo; nadie más.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 15:00:00', 'UTC'));
    config(['growth.state_path' => sys_get_temp_dir().'/igr-no-state', 'igr-plans.invoices.platform_email' => null, 'igr-monitor.heartbeats' => []]);
    Mail::fake();
    Http::fake();
    $this->admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->ws = $this->workspaceFor($this->userWith2fa(), 'Pinturas La 14');
    /** Una vuelta de la tarea, como el proceso que lanza el programador, y la revisión de cada minuto. */
    $this->turn = function (?string $broken, int $minutes = 1): void {
        TaskFailures::begin('igr:billing:status');
        KeepGoing::each('billing.status', [$this->ws->id, 'OTRO'], fn (string $id) => throw_if($id === $broken, new RuntimeException('ana@correo.test no existe')), fn (string $id): array => ['workspace' => $id]);
        TaskFailures::settle('igr:billing:status');
        Cache::put(InstallationDoctor::SCHEDULER_HEARTBEAT, now()->getTimestamp(), 3600);
        Artisan::call('growth:monitor', ['--ping' => true]);
        $this->travel($minutes)->minutes();
    };
    $this->tasks = fn (): array => collect($this->actingAs($this->admin)->getJson('/api/platform/doctor')->assertOk()->json('issues'))->where('kind', 'task')->values()->all();
    $this->mails = fn (bool $solved): int => Mail::sent(PlatformAlertMail::class, fn (PlatformAlertMail $m) => $m->key === 'tasks' && $m->solved === $solved)->count();
});

it('un tropiezo no es un aviso; en cada vuelta, sí: cuál, en qué negocio y desde cuándo, una sola vez', function () {
    ($this->turn)($this->ws->id, 5);
    ($this->turn)(null, 5);
    ($this->turn)($this->ws->id, 5);
    expect(($this->tasks)())->toBe([])->and(($this->mails)(false))->toBe(0);

    foreach (range(1, 5) as $_) {
        ($this->turn)($this->ws->id, 5);
    }
    $issue = ($this->tasks)()[0];
    expect($issue['workspace']['name'])->toBe('Pinturas La 14')
        ->and($issue['title'])->toContain('estado de cobro')
        ->and(CarbonImmutable::parse($issue['since'])->toIso8601ZuluString())->toBe('2026-11-17T15:10:00Z')
        ->and(json_encode($issue))->not->toContain('ana@correo.test');
    expect(($this->mails)(false))->toBe(1);
    Mail::assertSent(PlatformAlertMail::class, fn (PlatformAlertMail $m) => str_contains($m->render(), 'Pinturas La 14') && ! str_contains($m->render(), 'ana@correo.test'));

    ($this->turn)(null);
    ($this->turn)(null);
    expect(($this->tasks)())->toBe([])->and(($this->mails)(true))->toBe(1)->and(DB::table('platform_task_failures')->count())->toBe(0);
});

it('lo que falla en una petición o en una cola no es una tarea que falla en cada vuelta', function () {
    foreach (range(1, 6) as $_) {
        KeepGoing::run('privacy.erase_money', fn () => throw new RuntimeException('x'), ['workspace' => $this->ws->id]);
        $this->travel(5)->minutes();
    }
    expect(DB::table('platform_task_failures')->count())->toBe(0);
    // Un comando que llama a otro es la misma vuelta: el de adentro no la cierra.
    TaskFailures::begin('igr:billing:status');
    KeepGoing::run('billing.status', fn () => throw new RuntimeException('x'), ['workspace' => $this->ws->id]);
    TaskFailures::begin('igr:billing:usage');
    TaskFailures::settle('igr:billing:usage');
    KeepGoing::run('billing.status', fn () => throw new RuntimeException('x'), ['workspace' => $this->ws->id]);
    TaskFailures::settle('igr:billing:status');
    expect((int) DB::table('platform_task_failures')->value('failures'))->toBe(1);
});

it('una tarea que falla entera cuenta por vuelta y se olvida cuando sale bien', function () {
    $task = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'igr:campaigns:tick'));
    foreach (range(1, 12) as $_) {
        $task->exitCode = 1;
        event(new ScheduledTaskFinished($task, 0.1));
        event(new ScheduledTaskFailed($task, new RuntimeException('x')));
        $this->travel(1)->minutes();
    }
    expect(($this->tasks)())->toHaveCount(1)->and(($this->tasks)()[0]['workspace'])->toBeNull();
    $task->exitCode = 0;
    event(new ScheduledTaskFinished($task, 0.1));
    expect(($this->tasks)())->toBe([]);
});

it('el resumen dice qué canal de un cliente no envía, sin su número, y solo lo ve la plataforma', function () {
    ChannelAccount::withoutWorkspaceScope()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'status' => 'active',
        'display_name' => 'WhatsApp de la tienda', 'identity' => '+573001234567'])->forceFill(['problem' => 'billing', 'problem_since' => now()->subHours(3)])->save();
    $issues = $this->actingAs($this->admin)->getJson('/api/platform/doctor')->assertOk()->json('issues');
    $channel = collect($issues)->firstWhere('kind', 'channel');
    expect($channel['title'])->toContain('WhatsApp')->and($channel['workspace']['name'])->toBe('Pinturas La 14')->and($channel['workspace']['account'])->toStartWith('acc_')
        ->and($channel['since'])->not->toBeNull()->and(json_encode($issues))->not->toContain('3001234567');
    $this->actingAs($this->userWith2fa())->getJson('/api/platform/doctor')->assertForbidden();
});
