<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings\Tips;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\TemplatePreview;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Los pasos de WhatsApp de las automatizaciones encendidas que todavía no tienen «Con el chat abierto, como mensaje del chat» y cuya plantilla
 * sí puede salir así (0.94.0).
 */
final class OpenChatSteps
{
    public const OPTION = 'chat_when_open';

    /** @return array<string, array{flow: Flow, nodes: list<string>}> */
    public static function off(Workspace $workspace): array
    {
        $flows = Flow::query()->where('workspace_id', $workspace->id)->where('status', Flow::ACTIVE)->whereNotNull('current_version_id')->get()->keyBy('current_version_id');
        $steps = $templates = [];
        foreach (FlowVersion::query()->whereIn('id', $flows->keys()->all())->get() as $version) {
            foreach ($version->parsed()->nodes as $id => $node) {
                if ($node['type'] !== NodeTypes::SEND_WHATSAPP || ($node['config'][self::OPTION] ?? false) === true) {
                    continue;
                }
                $template = TemplateRef::resolve($workspace->id, 'whatsapp', $node['config']['template_id'] ?? null, $node['config']['template_key'] ?? null);
                if ($template !== null) {
                    $steps[] = [$version->id, (string) $id, $template];
                    $templates[$template] = true;
                }
            }
        }
        $fits = $templates === [] ? [] : array_column(TemplatePreview::options($workspace->id, array_map('strval', array_keys($templates))), 'chat_fits', 'id');
        $out = [];
        foreach ($steps as [$version, $node, $template]) {
            $flow = $flows->get($version);
            if ($flow !== null && ($fits[TemplateRef::encode($template)] ?? null) === true) {
                $out[$flow->id] = ['flow' => $flow, 'nodes' => [...($out[$flow->id]['nodes'] ?? []), $node]];
            }
        }

        return $out;
    }
}
