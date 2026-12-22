<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Templates\Support\WhatsAppApproval;
use Illuminate\Support\Facades\DB;

/**
 * Los textos de WhatsApp de un flujo frente a Meta (0.28.0, revisión M1): cuáles siguen en revisión y cuáles no se
 * pueden enviar (rechazados, pausados, sin enlazar), con el motivo en palabras. Lo usan la biblioteca al crear el flujo
 * (para dejarlo «esperando que Meta apruebe los mensajes») y `ActivateWaitingFlows` (para activarlo cuando todos quedan
 * aprobados).
 */
final class WaitingForMeta
{
    /**
     * @param  array<string, mixed>  $graph
     * @return array{pending: list<string>, blocked: list<string>} nombres de los que esperan a Meta y motivos de los que no pueden salir
     */
    public static function check(string $workspaceId, array $graph): array
    {
        $pending = [];
        $blocked = [];
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            if (! is_array($node) || ($node['type'] ?? null) !== 'send_whatsapp') {
                continue;
            }
            $config = (array) ($node['config'] ?? []);
            $id = TemplateRef::resolve($workspaceId, 'whatsapp', $config['template_id'] ?? null, $config['template_key'] ?? null);
            if ($id === null && is_string($config['template_key'] ?? null) && $config['template_key'] !== '') {
                $found = DB::table('templates')->where('workspace_id', $workspaceId)->where('channel', 'whatsapp')->where('status', '!=', 'archived')
                    ->where('library_key', $config['template_key'])->orderByDesc('updated_at')->value('id');
                $id = is_string($found) ? $found : null;
            }
            if ($id === null) {
                $blocked[] = __('Falta el texto de WhatsApp de un paso: elígelo o escríbelo en la automatización.');

                continue;
            }
            $issue = WhatsAppApproval::issue($workspaceId, $id, is_string($config['channel_account_id'] ?? null) && $config['channel_account_id'] !== '' ? $config['channel_account_id'] : null);
            if ($issue === null) {
                continue;
            }
            if ($issue['code'] === WhatsAppApproval::PENDING) {
                $pending[] = (string) $issue['name'];
            } else {
                $blocked[] = $issue['message'];
            }
        }

        return ['pending' => array_values(array_unique($pending)), 'blocked' => array_values(array_unique($blocked))];
    }
}
