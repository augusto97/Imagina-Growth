<?php

declare(strict_types=1);

namespace App\Domain\Templates\Actions;

use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * El relevo de una plantilla de WhatsApp en uso (0.78.0): cuando Meta aprueba el cambio que esperaba, desde ese momento sale
 * ese y no el anterior. La anterior sigue en Meta: la puede estar usando el mensaje de una campaña.
 */
final class SwitchWaTemplate
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(WaTemplate $approved): void
    {
        $waiting = Template::withoutWorkspaceScope()->where('workspace_id', $approved->workspace_id)->where('wa_next_template_id', $approved->id)->get();
        foreach ($waiting as $template) {
            // Al cambiar la enlazada, `Template` limpia el cambio que esperaba.
            $template->forceFill(['wa_template_id' => $approved->id, 'variables' => $template->wa_next_variables ?? []])->save();
            $this->audit->handle('wa_template.switched', $template, ['name' => $approved->name], $approved->workspace_id);
        }
    }
}
