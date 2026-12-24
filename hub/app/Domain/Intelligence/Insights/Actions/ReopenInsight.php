<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Actions;

use App\Domain\Intelligence\Insights\Queries\OpenInsights;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;

/** Volver a abrir una recomendación atendida (0.89.0): desde su pantalla y al deshacer lo que se aprobó en «Para hoy». */
final class ReopenInsight
{
    public function __construct(private readonly OpenInsights $open, private readonly RecordAuditLog $audit) {}

    public function handle(Workspace $workspace, Insight $insight): void
    {
        if ($insight->status === 'actioned') {
            $this->open->reopen($workspace, $insight);
        }
        $insight->forceFill(['status' => 'seen', 'dismissed_at' => null, 'snoozed_until' => null])->save();
        $this->audit->handle('insight.seen', $insight, ['detector' => $insight->detector_key], (string) $insight->workspace_id);
    }
}
