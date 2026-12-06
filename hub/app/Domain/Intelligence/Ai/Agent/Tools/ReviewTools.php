<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\ReviewTopics;
use App\Domain\Intelligence\Ai\Data\AiTool;

/**
 * `request_review(topic, why)` (0.22.0, docs/diseno/acciones-revisor.md §3.3): solo con el revisor encendido. El modelo
 * la usa cuando la conversación toca un tema delicado de la lista; la respuesta que escriba en ese turno espera la
 * aprobación de una persona antes de salir (`SalesAgent`). El enum son los temas encendidos y los propios.
 */
final class ReviewTools
{
    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        $topics = array_column(ReviewTopics::active($run->settings), 'key');
        if ($topics === []) {
            return [];
        }

        return [new AiTool('request_review',
            'Pide que una persona del equipo revise tu respuesta antes de enviarla, cuando la conversación toca uno de los «Temas que revisa una persona». Úsala una vez y después escribe tu respuesta como siempre: el sistema la guarda hasta que la aprueben.',
            ['type' => 'object', 'properties' => (object) [
                'topic' => ['type' => 'string', 'enum' => $topics, 'description' => 'El tema delicado de la lista'],
                'why' => ['type' => 'string', 'description' => 'En una frase, para el equipo: por qué hay que revisarla. Sin correos ni teléfonos.'],
            ], 'required' => ['topic', 'why'], 'additionalProperties' => false],
            function (array $in) use ($run, $topics): array {
                $topic = (string) ($in['topic'] ?? '');
                if (! in_array($topic, $topics, true)) {
                    return ['ok' => false, 'note' => 'Ese tema no está en la lista; responde como siempre.'];
                }
                $run->reviewRequest = ['topic' => $topic, 'why' => mb_substr(trim((string) ($in['why'] ?? '')), 0, 300)];

                return ['ok' => true, 'next' => 'Escribe tu respuesta para el cliente como siempre; una persona del equipo la revisa antes de que salga. No le digas que la están revisando.'];
            })];
    }
}
