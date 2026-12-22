<?php

/*
 * La bandeja (modulos.md M11).
 *
 * `tasks` (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.6): las acciones que un asesor inicia dentro de un chat
 * (agendar una cita o pedir datos). Los topes cuidan a la persona, para no insistirle, y el costo de los mensajes.
 */
return [
    'tasks' => [
        // Cuánto se espera a que termine de escribir: dos mensajes seguidos cuentan como una respuesta.
        'debounce_seconds' => (int) env('IGR_CHAT_TASK_DEBOUNCE_SECONDS', 3),
        // Cuántos mensajes puede mandar una acción; después sigue el asesor.
        'max_messages' => ['booking' => 12, 'questions' => 20],
        // Sin respuesta en este tiempo, la acción se cierra sola.
        'no_answer_minutes' => 120,
        // Lo que puede durar en total.
        'max_hours' => 24,
        // Una fecha que entendió la IA más lejos que esto no vale.
        'max_days_ahead' => 180,
    ],
];
