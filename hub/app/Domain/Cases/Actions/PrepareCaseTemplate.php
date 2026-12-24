<?php

declare(strict_types=1);

namespace App\Domain\Cases\Actions;

use App\Domain\Cases\Support\CaseNews;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Templates\Actions\RequestNoticeTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Pedir la aprobación» de «Novedad de tu caso» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): la deja en Plantillas, la manda a revisión de
 * Meta (`RequestNoticeTemplate`) y la elige para avisarles a los clientes por WhatsApp.
 */
final class PrepareCaseTemplate
{
    public function __construct(private readonly RequestNoticeTemplate $request) {}

    public function handle(Workspace $workspace, ?string $userId): void
    {
        $this->request->handle($workspace, CaseNews::TEMPLATE, fn () => CaseNews::template($workspace), $userId,
            fn (Template $sent) => CaseSettings::save($workspace, ['template' => $sent->publicId()]));
    }
}
