<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Jobs;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\AppointmentEvents;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Lo que sale al marcar varias citas (0.94.0, `MarkVisits`), cuando ya no se puede deshacer: el evento de cada una que siga como se marcó.
 * Si la marcaron, lo deshicieron y la volvieron a marcar, avisa solo la última vez.
 */
final class AnnounceMarkedVisits implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /**
     * @param  list<array{id: string, status: string, quiet: bool}>  $visits  `quiet`: cuenta, pero no le escribe a la persona
     */
    public function __construct(public string $workspaceIdValue, public array $visits, public string $token)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /**
     * De quién es ahora el aviso de esas citas: el de la última vez que se marcaron.
     *
     * @param  list<string>  $ids
     */
    public static function hold(array $ids, string $token): void
    {
        Cache::putMany(array_fill_keys(array_map(self::key(...), $ids), $token), now()->addDay());
    }

    public function handle(): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        $rows = Appointment::query()->whereIn('id', array_column($this->visits, 'id'))->get()->keyBy('id');
        foreach ($this->visits as $v) {
            $visit = $rows->get($v['id']);
            // Sin la marca (se vació la caché) manda cómo está la cita.
            $latest = Cache::get(self::key($v['id'])) ?? $this->token;
            if ($visit === null || $visit->status !== $v['status'] || $latest !== $this->token) {
                continue;
            }
            AppointmentEvents::status($workspace, $visit, $v['status'], startsFlows: ! $v['quiet']);
            Cache::put(self::key($v['id']), 'sent', now()->addDay());
        }
    }

    private static function key(string $id): string
    {
        return 'bookings:marked:'.$id;
    }
}
