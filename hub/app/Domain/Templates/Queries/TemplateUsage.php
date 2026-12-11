<?php

declare(strict_types=1);

namespace App\Domain\Templates\Queries;

use App\Domain\Flows\Support\TemplateRef;
use Illuminate\Support\Facades\DB;

/**
 * Dónde se usa cada plantilla (0.28.0, M2): «Se usa en N automatizaciones / M campañas» en la lista. Una automatización
 * cuenta si su última versión (publicada o en borrador) tiene un paso con la plantilla (`config.template_id`, público
 * o ULID) o con su clave de la biblioteca (`config.template_key` = `library_key`); las archivadas no cuentan. Una
 * campaña cuenta si la plantilla es la suya o la de una variante; las canceladas no cuentan. Dos consultas en total.
 */
final class TemplateUsage
{
    /**
     * @param  array<int, array{id: string, library_key: string|null}>  $templates
     * @return array<string, array{flows: int, campaigns: int}> por ID interno
     */
    public static function for(string $workspaceId, array $templates): array
    {
        $usage = [];
        $byKey = [];
        foreach ($templates as $t) {
            $usage[$t['id']] = ['flows' => 0, 'campaigns' => 0];
            if ($t['library_key'] !== null && $t['library_key'] !== '') {
                $byKey[$t['library_key']][] = $t['id'];
            }
        }
        if ($usage === []) {
            return [];
        }

        $versions = DB::table('flow_versions as v')
            ->join('flows as f', 'f.id', '=', 'v.flow_id')
            ->where('v.workspace_id', $workspaceId)->where('f.workspace_id', $workspaceId)->where('f.status', '!=', 'archived')
            ->whereRaw('v.version = (SELECT MAX(v2.version) FROM flow_versions v2 WHERE v2.flow_id = v.flow_id)')
            ->get(['v.flow_id', 'v.graph']);
        foreach ($versions as $row) {
            $graph = json_decode((string) $row->graph, true);
            $seen = [];
            foreach ((array) ($graph['nodes'] ?? []) as $node) {
                $config = is_array($node) ? (array) ($node['config'] ?? []) : [];
                if (is_string($config['template_id'] ?? null) && $config['template_id'] !== '') {
                    $seen[TemplateRef::decode($config['template_id'])] = true;
                }
                if (is_string($config['template_key'] ?? null)) {
                    foreach ($byKey[$config['template_key']] ?? [] as $id) {
                        $seen[$id] = true;
                    }
                }
            }
            foreach (array_keys($seen) as $id) {
                if (isset($usage[$id])) {
                    $usage[$id]['flows']++;
                }
            }
        }

        $campaigns = DB::table('campaigns')->where('workspace_id', $workspaceId)->where('status', '!=', 'cancelled')
            ->get(['template_id', 'variants']);
        foreach ($campaigns as $row) {
            $ids = [];
            if ($row->template_id !== null) {
                $ids[(string) $row->template_id] = true;
            }
            foreach ((array) json_decode((string) ($row->variants ?? '[]'), true) as $variant) {
                if (is_array($variant) && is_string($variant['template_id'] ?? null)) {
                    $ids[TemplateRef::decode($variant['template_id'])] = true;
                }
            }
            foreach (array_keys($ids) as $id) {
                if (isset($usage[$id])) {
                    $usage[$id]['campaigns']++;
                }
            }
        }

        return $usage;
    }
}
