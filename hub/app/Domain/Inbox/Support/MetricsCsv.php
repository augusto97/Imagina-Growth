<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Workspaces\Models\Workspace;
use App\Support\Csv;

/** «Descargar» en las métricas de la bandeja (0.81.0): el resumen del periodo y, abajo, una fila por persona. Los tiempos van en minutos. */
final class MetricsCsv
{
    /**
     * @param  array<string, mixed>  $m  lo que da `InboxMetrics::handle`
     * @param  list<list<string|int|float>>  $more  los bloques que van después (0.88.0: cómo terminaron los chats)
     */
    public static function write(Workspace $workspace, array $m, string $from, string $to, array $more = []): void
    {
        $out = fopen('php://output', 'wb');
        if ($out === false) {
            return;
        }
        fwrite($out, "\xEF\xBB\xBF");
        $put = function (array $row) use ($out): void {
            fputcsv($out, Csv::row(array_values($row)), ',', '"', '');
        };
        $money = (string) $workspace->currency;
        foreach ([
            [__('Desde'), $from], [__('Hasta'), $to],
            [__('Conversaciones'), $m['opened']], [__('Cerradas'), $m['resolved']],
            [__('Primera respuesta del equipo (minutos)'), self::minutes($m['first_response']['median'])],
            [__('Primera respuesta de la IA (minutos)'), self::minutes($m['ai']['first_response']['median'])],
            [__('Tiempo hasta cerrar (minutos)'), self::minutes($m['resolution']['median'])],
            [__('Mensajes de la IA'), $m['ai']['messages']], [__('Chats que la IA pasó al equipo'), $m['ai']['handoffs']],
            [__('Pedidos vendidos en el chat'), $m['sales']['orders']], [__('Ventas en el chat (:currency)', ['currency' => $money]), $m['sales']['revenue']],
            [__('Calificación de los clientes (1 a 5)'), $m['rating']['avg'] ?? ''], [__('Respuestas tarde'), $m['service']['enabled'] ? $m['service']['late'] : ''],
            [],
        ] as $row) {
            $put($row);
        }
        $put([__('Persona'), __('Sigue en el equipo'), __('Conversaciones'), __('Mensajes'), __('Primera respuesta (minutos)'), __('Cerradas'), __('Horas conectadas'),
            __('Calificación'), __('Calificaciones'), __('Respuestas tarde'), __('Pedidos'), __('Ventas (:currency)', ['currency' => $money])]);
        foreach ($m['agents'] as $a) {
            $put([$a['name'], $a['gone'] ? __('No') : __('Sí'), $a['conversations'], $a['messages'], self::minutes($a['first_response']['median']), $a['resolved'],
                round($a['connected_seconds'] / 3600, 1), $a['rating']['avg'] ?? '', $a['rating']['count'], $a['late'], $a['orders'], $a['revenue']]);
        }
        foreach ($more as $row) {
            $put($row);
        }
        fclose($out);
    }

    private static function minutes(?int $seconds): string
    {
        return $seconds === null ? '' : (string) round($seconds / 60, 1);
    }
}
