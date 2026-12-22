<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Las automatizaciones «Pago pendiente» ya creadas esperaban 2 horas para el primer recordatorio, y WooCommerce cancela el
 * pedido a los 60 minutos: nunca llegaba a tiempo. Pasan a 35 minutos desde el pedido, como la de la biblioteca (0.75.0).
 * Solo cambia la espera que sigue como venía (2 horas); una que alguien ajustó se respeta. Los recorridos que ya esperan
 * conservan su hora. Los datos de la cuenta para transferir llegan al volver a crearla: necesitan un texto que Meta aprueba.
 */
return new class extends Migration
{
    private const BEFORE = ['mode' => 'duration', 'duration' => ['value' => 2, 'unit' => 'hours']];

    private const AFTER = ['mode' => 'until_date', 'anchor' => 'prop', 'path' => 'order.created_at', 'offset' => ['value' => 35, 'unit' => 'minutes'], 'direction' => 'after', 'if_past' => 'continue'];

    public function up(): void
    {
        $this->swap(self::BEFORE, self::AFTER);
    }

    public function down(): void
    {
        $this->swap(self::AFTER, self::BEFORE);
    }

    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     */
    private function swap(array $from, array $to): void
    {
        DB::table('flows')->where('template_key', 'payment_pending')->select(['id', 'workspace_id'])->orderBy('id')->chunk(200, function ($flows) use ($from, $to): void {
            foreach ($flows as $flow) {
                foreach (DB::table('flow_versions')->where('workspace_id', $flow->workspace_id)->where('flow_id', $flow->id)->get(['id', 'graph']) as $version) {
                    $graph = json_decode((string) $version->graph, true);
                    $changed = false;
                    foreach (is_array($graph) ? (array) ($graph['nodes'] ?? []) : [] as $i => $node) {
                        // Sin importar el orden de las claves: MariaDB guarda el JSON tal cual, pero el editor lo reordena.
                        if (($node['id'] ?? null) === 'w1' && ($node['type'] ?? null) === 'wait' && ($node['config'] ?? null) == $from) {
                            $graph['nodes'][$i]['config'] = $to;
                            $changed = true;
                        }
                    }
                    if ($changed) {
                        DB::table('flow_versions')->where('workspace_id', $flow->workspace_id)->where('id', $version->id)->update(['graph' => json_encode($graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
                    }
                }
            }
        });
    }
};
