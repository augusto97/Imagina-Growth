<?php

declare(strict_types=1);

namespace App\Domain\Templates\Actions;

use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * «Guardar como plantilla» (0.62.0, modulos.md M08 y M10): el mensaje de una campaña pasa a Plantillas como una copia
 * reutilizable (sin campaña ni clave de la biblioteca). Queda lista si no tiene errores; si no, en borrador. Un WhatsApp
 * conserva su aprobada de Meta: la plantilla nueva no pide otra aprobación mientras no cambie el texto.
 */
final class SaveMessageAsTemplate
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(Workspace $workspace, Template $message, string $name, ?string $userId): Template
    {
        if (! $message->isCampaignMessage()) {
            throw ValidationException::withMessages(['template' => __('Esta ya es una plantilla de Plantillas.')]);
        }
        $name = mb_substr(trim($name), 0, 160);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('Ponle un nombre a la plantilla.')]);
        }
        $copy = $message->replicate(['campaign_id', 'library_key', 'created_by']);
        $copy->forceFill(['campaign_id' => null, 'library_key' => null, 'name' => $name, 'created_by' => $userId]);
        // Un WhatsApp conserva su estado (en borrador hasta que Meta lo apruebe o se use sin Meta); lo demás, lista sin errores.
        $copy->status = $copy->channel === 'whatsapp'
            ? ($message->status === 'archived' ? 'draft' : $message->status)
            : (TemplateChecks::hasErrors(TemplateChecks::run($copy, $workspace)) ? 'draft' : 'ready');
        $copy->save();
        $this->audit->handle('template.saved_from_campaign', $copy, ['name' => $copy->name, 'channel' => $copy->channel], $workspace->id);

        return $copy;
    }
}
