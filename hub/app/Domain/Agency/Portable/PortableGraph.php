<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

use App\Domain\Flows\Graph\NodeTypes;

/**
 * Los pasos de una automatización que apuntan a gente o sistemas de un cliente (0.75.0): a quién avisa el equipo, a quién le pasa el chat y a
 * qué dirección va el webhook. No viajan a otro negocio: con ellos, el vendedor del primero recibía los datos de los clientes
 * del segundo. Se limpian al exportar y otra vez al aplicar, por las plantillas guardadas antes de esta versión.
 */
final class PortableGraph
{
    /**
     * @param  array<array-key, mixed>  $graph
     * @param  list<string>  $warnings
     * @return array<array-key, mixed>
     */
    public static function clean(array $graph, array &$warnings): array
    {
        if (! is_array($graph['nodes'] ?? null)) {
            return $graph;
        }
        foreach ($graph['nodes'] as $i => $node) {
            $config = is_array($node) && is_array($node['config'] ?? null) ? $node['config'] : [];
            $type = is_array($node) ? ($node['type'] ?? null) : null;
            if ($type === NodeTypes::NOTIFY_TEAM && ! empty($config['recipients'])) {
                $graph['nodes'][$i]['config']['recipients'] = [];
                $graph['nodes'][$i]['config']['to_owners'] = true;
                $warnings[] = (string) __('El paso «Avisar al equipo» llega sin los correos ni teléfonos del negocio de origen: elige a quién avisar.');
            }
            // A quién se le pasa el chat (0.93.0): esa persona o ese equipo no está en el otro negocio.
            if ($type === NodeTypes::ASSIGN_AGENT && (isset($config['user_id']) || isset($config['team_id']))) {
                unset($graph['nodes'][$i]['config']['user_id'], $graph['nodes'][$i]['config']['team_id']);
                $warnings[] = (string) __('El paso «Asignar a una persona o equipo» llega sin la persona o el equipo de origen: elige quién recibe el chat aquí.');
            }
            if ($type === NodeTypes::SEND_WHATSAPP) {
                unset($graph['nodes'][$i]['config']['channel_account_id']); // el número es del negocio de origen: allá, en automático (0.77.0)
            }
            if ($type === NodeTypes::WEBHOOK && trim((string) ($config['url'] ?? '')) !== '') {
                $graph['nodes'][$i]['config']['url'] = '';
                $warnings[] = (string) __('El paso «Webhook» llega sin dirección: la del origen es de otro negocio. Escribe la de este.');
            }
        }

        return $graph;
    }
}
