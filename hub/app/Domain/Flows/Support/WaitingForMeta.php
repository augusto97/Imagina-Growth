<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Templates\Support\WhatsAppApproval;
use Illuminate\Support\Facades\DB;

/**
 * Los textos de WhatsApp de un flujo frente a Meta (0.28.0, revisión M1): cuáles siguen en revisión y cuáles no se
 * pueden enviar (rechazados, pausados, sin enlazar), con el motivo en palabras. Lo usan la biblioteca al crear el flujo y
 * «Publicar y activar» (para dejarlo «esperando que Meta apruebe los mensajes») y `ActivateWaitingFlows` (para activarlo
 * cuando todos quedan aprobados).
 */
final class WaitingForMeta
{
    /**
     * @param  array<string, mixed>  $graph
     * @return array{pending: list<string>, blocked: list<string>} nombres de los que esperan a Meta y motivos de los que no pueden salir
     */
    public static function check(string $workspaceId, array $graph): array
    {
        $issues = self::issues($workspaceId, $graph);

        return [
            'pending' => array_values(array_unique(array_filter(array_column($issues, 'pending')))),
            'blocked' => array_values(array_unique(array_column(array_filter($issues, fn (array $issue): bool => $issue['pending'] === null), 'message'))),
        ];
    }

    /**
     * ¿Lo único que le falta es que Meta apruebe sus mensajes? (0.84.0): la persona no tiene nada que corregir y se puede dejar lista
     * para que se active sola.
     *
     * @param  array<string, mixed>  $graph
     * @param  array<string, list<string>>  $missing  lo que dijo `GraphValidator`, por paso
     */
    public static function isAllThatIsLeft(string $workspaceId, array $graph, array $missing): bool
    {
        if ($missing === []) {
            return false;
        }
        $pending = array_filter(self::issues($workspaceId, $graph), fn (array $issue): bool => $issue['pending'] !== null);
        foreach ($missing as $node => $messages) {
            if ($messages !== [$pending[$node]['message'] ?? null]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Lo que Meta todavía no deja enviar, por paso; `pending`, el nombre del mensaje si solo está en revisión.
     *
     * @param  array<string, mixed>  $graph
     * @return array<string, array{message: string, pending: string|null}>
     */
    private static function issues(string $workspaceId, array $graph): array
    {
        $issues = [];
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
            $key = (string) ($node['id'] ?? count($issues));
            if ($id === null) {
                $issues[$key] = ['message' => __('Falta el texto de WhatsApp de un paso: elígelo o escríbelo en la automatización.'), 'pending' => null];

                continue;
            }
            $issue = WhatsAppApproval::issue($workspaceId, $id, is_string($config['channel_account_id'] ?? null) && $config['channel_account_id'] !== '' ? $config['channel_account_id'] : null);
            if ($issue !== null) {
                $issues[$key] = ['message' => $issue['message'], 'pending' => $issue['code'] === WhatsAppApproval::PENDING ? (string) $issue['name'] : null];
            }
        }

        return $issues;
    }
}
