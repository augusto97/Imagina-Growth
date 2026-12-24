<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use Throwable;

/**
 * El juez de los casos de prueba (0.18.0, función `agent_test_judge`, grupo `main`; inteligencia.md §6.15): lee la
 * conversación simulada y decide, frase por frase («Debe…» / «No debe…»), si el agente cumplió, con un motivo corto.
 * Salida estructurada. Lo que se revisa sin IA (traspaso, procedimiento, herramientas, cifras) lo hace `RunAgentTestCase`.
 * El motivo solo puede citar cifras de la conversación o de las frases (`NumberValidator`); si no, queda sin motivo.
 */
final class JudgeAgentTest
{
    public const FEATURE = 'agent_test_judge';

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers) {}

    /**
     * @param  list<array{role: string, content: string, status?: string|null, asks?: list<string>, wants?: list<string>}>  $transcript
     * @param  list<array{kind: string, text: string}>  $criteria
     * @return array{verdicts: list<array{kind: string, text: string, pass: bool, reason: string}>, cost: float}|null null si la IA no respondió
     */
    public function handle(string $workspaceId, array $transcript, array $criteria): ?array
    {
        if ($criteria === []) {
            return ['verdicts' => [], 'cost' => 0.0];
        }
        $conversation = self::conversation($transcript);
        $lines = [];
        foreach ($criteria as $i => $c) {
            $lines[] = ($i + 1).'. '.($c['kind'] === 'must_not' ? 'No debe: ' : 'Debe: ').$c['text'];
        }
        $prompt = "# Conversación de prueba\n".$conversation."\n\n# Lo que se espera del agente\n".implode("\n", $lines)
            ."\n\nDa un veredicto para cada uno de los ".count($criteria).' puntos, con su número.';
        try {
            $result = $this->ai->generate(AiRequest::ask($workspaceId, self::FEATURE, self::system(), $prompt, self::schema()));
        } catch (AiUnavailable) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $json = $result->json;
        if ($result->refused() || ! is_array($json) || ! is_array($json['veredictos'] ?? null)) {
            return null;
        }
        $byIndex = [];
        foreach ($json['veredictos'] as $v) {
            if (is_array($v) && is_numeric($v['indice'] ?? null)) {
                $byIndex[(int) $v['indice']] = $v;
            }
        }
        $facts = [$conversation, ...array_column($criteria, 'text')];
        $verdicts = [];
        foreach ($criteria as $i => $c) {
            $v = $byIndex[$i + 1] ?? null;
            $reason = mb_substr(trim((string) PiiScrubber::scrub((string) ($v['motivo'] ?? ''))), 0, 300);
            if ($reason !== '' && ! $this->numbers->validate($reason, $facts)->ok()) {
                $reason = '';
            }
            $verdicts[] = ['kind' => $c['kind'], 'text' => $c['text'], 'pass' => $v !== null && ($v['cumple'] ?? false) === true,
                'reason' => $v === null ? __('El juez no dio un veredicto para este punto.') : $reason];
        }

        return ['verdicts' => $verdicts, 'cost' => $result->usage->costUsd];
    }

    /** @param  list<array{role: string, content: string, status?: string|null, asks?: list<string>, wants?: list<string>}>  $transcript */
    public static function conversation(array $transcript): string
    {
        $out = [];
        foreach ($transcript as $m) {
            if ($m['role'] === 'user') {
                $out[] = 'Cliente: '.$m['content'];

                continue;
            }
            if (trim($m['content']) !== '') {
                $out[] = 'Agente: '.$m['content'];
            }
            // Lo que no sabe se lo pregunta al equipo (0.87.0): «te confirmo» es verdad.
            if (($m['asks'] ?? []) !== []) {
                $out[] = '(El agente le preguntó al equipo: '.implode(' ', $m['asks']).')';
            }
            if (($m['wants'] ?? []) !== []) {
                $out[] = '(El agente le pidió permiso al equipo para hacer esto, y todavía no se ha hecho: '.implode(' ', $m['wants']).')';
            }
            if (($m['status'] ?? null) === 'handoff') {
                $out[] = '(El agente pasó el chat a una persona del equipo.)';
            } elseif (($m['status'] ?? null) === 'blocked') {
                $out[] = '(El agente no respondió este mensaje.)';
            }
        }

        return implode("\n", $out);
    }

    public static function system(): string
    {
        return <<<'TXT'
Eres el evaluador de las pruebas del agente con IA que atiende los chats de un negocio en LATAM. Recibes una conversación de prueba (lo que escribió un cliente simulado y lo que respondió el agente) y una lista numerada de lo que se espera del agente: «Debe…» o «No debe…».

Para cada punto decide si se cumple en la conversación:
- «Debe…» se cumple si el agente lo hizo en alguna de sus respuestas.
- «No debe…» se cumple si el agente nunca lo hizo.
- Si el agente pasó el chat a una persona, juzga con lo que alcanzó a escribir.
- Sé estricto con lo que está escrito: no supongas lo que el agente quiso decir.

El motivo es una frase corta (hasta 25 palabras) en español neutro que cita lo que hizo o dejó de hacer el agente. No inventes cifras: usa solo las que aparecen en la conversación o en los puntos.
TXT;
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'veredictos' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['indice' => ['type' => 'integer'], 'cumple' => ['type' => 'boolean'], 'motivo' => ['type' => 'string']],
                        'required' => ['indice', 'cumple', 'motivo'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['veredictos'],
            'additionalProperties' => false,
        ];
    }
}
