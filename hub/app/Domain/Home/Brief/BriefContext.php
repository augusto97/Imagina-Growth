<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief;

use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/** Lo que comparten las fuentes de «Para hoy»: la hora en la zona del negocio, lo que ya se sabe de él y para quién es. */
final readonly class BriefContext
{
    public function __construct(
        public CarbonImmutable $now,
        public StrategyContext $strategies,
        public WorkspaceRole $role,
        public ?string $userId = null,
    ) {}

    public static function for(Workspace $workspace, WorkspaceRole $role, ?string $userId = null, ?CarbonImmutable $now = null): self
    {
        return new self(($now ?? CarbonImmutable::now())->setTimezone((string) ($workspace->timezone ?: 'America/Bogota')), StrategyContext::for($workspace), $role, $userId);
    }
}
