<?php

/*
 * Colas (0.72.0, docs/rendimiento.md §9): cuántos procesos atienden a la IA y el reparto justo entre negocios.
 * `growth-system` escribe los procesos en el .env según la RAM del servidor (docs/despliegue.md §7), así crecen solos
 * cuando el servidor crece.
 */

// Lo que un cliente está esperando en el chat: responderle, entender su nota de voz o su foto y saber qué pidió.
$aiLive = max(1, (int) env('IGR_AI_LIVE_PROCESSES', 2));
// Lo que puede esperar: resúmenes, calificaciones, pruebas del agente, sugerencias.
$ai = max(1, (int) env('IGR_AI_PROCESSES', 2));

return [
    'ai_live_processes' => $aiLive,
    'ai_processes' => $ai,

    /*
     * Reparto justo (`App\Support\Queue\FairRedisQueue`): cuántos trabajos de un mismo negocio pueden estar a la vez en
     * una cola, en espera y corriendo. Los demás de ese negocio esperan aparte, en orden, y entran a medida que terminan
     * los suyos: la campaña o la importación de un cliente no hace esperar a los otros. 0 = sin límite.
     */
    'fair' => [
        'enabled' => (bool) env('IGR_QUEUE_FAIR', true),
        'window' => (int) env('IGR_QUEUE_FAIR_WINDOW', 20),
        'windows' => [
            // La IA tarda segundos por respuesta: un negocio usa como mucho una parte de los procesos y siempre queda
            // alguno para los demás (con dos, los dos: un negocio solo no espera por nadie).
            'ai:live' => max(2, (int) ceil($aiLive * 0.6)),
            'ai' => max(1, (int) ceil($ai * 0.5)),
            // Importaciones y cálculos completos: de a uno por negocio.
            'analytics' => 1,
        ],
    ],
];
