<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Intelligence\Ai\Agent\Actions\DraftAgentProcedure;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * «Sugerir procedimientos desde mis chats» (0.17.0, cola `ai`, `DraftAgentProcedure::suggest`). Uno a la vez por espacio
 * de trabajo; mientras corre, la pantalla muestra «Leyendo tus chats…» (`runningKey`) y al terminar deja el resultado
 * (`resultKey`: cuántas propuestas llegaron a «Por revisar» o `failed`).
 */
final class SuggestAgentProcedures implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public int $uniqueFor = 3600;

    public function __construct(public string $workspaceIdValue, public ?string $userId = null)
    {
        $this->onQueue('ai');
    }

    public static function runningKey(string $workspaceId): string
    {
        return 'ws:'.$workspaceId.':agent:procedures:suggesting';
    }

    public static function resultKey(string $workspaceId): string
    {
        return 'ws:'.$workspaceId.':agent:procedures:suggested';
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(DraftAgentProcedure $draft): void
    {
        try {
            $workspace = Workspace::query()->find($this->workspaceIdValue);
            if ($workspace !== null) {
                $saved = $draft->suggest($workspace, $this->userId);
                Cache::put(self::resultKey($this->workspaceIdValue), ['count' => $saved ?? 0, 'failed' => $saved === null, 'at' => now()->toIso8601String()], 86400);
            }
        } finally {
            Cache::forget(self::runningKey($this->workspaceIdValue));
        }
    }

    public function failed(): void
    {
        Cache::forget(self::runningKey($this->workspaceIdValue));
        Cache::put(self::resultKey($this->workspaceIdValue), ['count' => 0, 'failed' => true, 'at' => now()->toIso8601String()], 86400);
    }
}
