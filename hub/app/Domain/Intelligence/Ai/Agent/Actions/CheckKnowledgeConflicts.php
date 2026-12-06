<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Models\Workspace;
use Throwable;

/**
 * Antes de enseñarle algo al agente (0.14.0, inteligencia.md §6.11), ¿choca o repite algo que ya sabe? Así el desorden no
 * entra: el dueño ve con qué choca y elige reemplazar lo de antes, guardar los dos o cambiar lo que escribe.
 *
 * Busca lo que habla del mismo tema (las mismas palabras con contenido) en la ficha, las preguntas frecuentes, los
 * textos, las reglas, las instrucciones y los procedimientos (0.17.0); si hay algo, le pregunta a la IA económica (`agent_knowledge_check`) si choca o
 * repite. Sin IA, con reglas: casi las mismas palabras es «repite»; el mismo tema con otras cifras es «choca».
 */
final class CheckKnowledgeConflicts
{
    public const FEATURE = 'agent_knowledge_check';

    private const MAX_CANDIDATES = 6;

    private const MAX_RESULTS = 3;

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers) {}

    /**
     * @param  string|null  $exceptRef  lo que se está editando (no choca consigo mismo)
     * @return list<array{ref: string, type: string, label: string, text: string, relation: string, reason: string, replaceable: bool}>
     */
    public function handle(Workspace $workspace, string $text, ?string $question = null, ?string $exceptRef = null): array
    {
        $new = trim(($question !== null ? $question.' ' : '').$text);
        $terms = self::stems($new);
        if ($terms === []) {
            return [];
        }
        $scored = [];
        foreach (KnowledgeInventory::items($workspace, false) as $item) {
            if ($item['ref'] === $exceptRef) {
                continue;
            }
            $other = self::stems(trim(($item['question'] ?? '').' '.$item['text']));
            $shared = count(array_intersect($terms, $other));
            $ratio = $shared / max(1, min(count($terms), count($other)));
            if ($shared >= 2 && $ratio >= 0.34) {
                $scored[] = ['item' => $item, 'shared' => $shared, 'ratio' => $ratio];
            }
        }
        if ($scored === []) {
            return [];
        }
        usort($scored, fn (array $a, array $b) => [$b['shared'], $b['ratio']] <=> [$a['shared'], $a['ratio']]);
        $candidates = array_slice($scored, 0, self::MAX_CANDIDATES);
        $found = $this->ai->available($workspace->id) ? $this->ask($workspace, $new, $candidates) : null;
        $found ??= self::byRules($new, $candidates);

        return array_slice($found, 0, self::MAX_RESULTS);
    }

    /**
     * @param  list<array{item: array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}, shared: int, ratio: float}>  $candidates
     * @return list<array{ref: string, type: string, label: string, text: string, relation: string, reason: string, replaceable: bool}>|null
     */
    private function ask(Workspace $workspace, string $new, array $candidates): ?array
    {
        $lines = [];
        foreach ($candidates as $i => $c) {
            $lines[] = '[c'.($i + 1).'] '.self::typeName($c['item']['type']).': '.trim(($c['item']['question'] !== null ? $c['item']['question'].' → ' : '').mb_substr($c['item']['text'], 0, 900));
        }
        $prompt = "Lo nuevo que le quieren enseñar:\n".$new."\n\nLo que ya sabe sobre temas parecidos:\n".implode("\n", $lines);
        try {
            $result = $this->ai->generate(AiRequest::ask($workspace->id, self::FEATURE, self::system(), $prompt, self::schema()));
        } catch (AiUnavailable) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $json = $result->json;
        if ($result->refused() || ! is_array($json) || ! is_array($json['resultados'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($json['resultados'] as $r) {
            $n = (int) ltrim(strtolower(trim((string) ($r['item'] ?? ''), ' []')), 'c');
            $c = $candidates[$n - 1] ?? null;
            $relation = match ((string) ($r['relacion'] ?? '')) {
                'choca' => 'conflict', 'repite' => 'duplicate', default => null,
            };
            if ($c === null || $relation === null) {
                continue;
            }
            $reason = trim((string) preg_replace('/\s+/u', ' ', (string) ($r['motivo'] ?? '')));
            if ($reason === '' || ! $this->numbers->validate($reason, [$new, ($c['item']['question'] ?? '').' '.$c['item']['text']])->ok()) {
                $reason = $relation === 'conflict' ? __('Habla de lo mismo y dice algo distinto.') : __('Dice casi lo mismo.');
            }
            $out[$c['item']['ref']] = self::result($c['item'], $relation, mb_substr($reason, 0, 240));
        }

        return array_values($out);
    }

    /**
     * Sin IA: casi las mismas palabras (y las mismas cifras) es «repite»; el mismo tema con otras cifras es «choca».
     *
     * @param  list<array{item: array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}, shared: int, ratio: float}>  $candidates
     * @return list<array{ref: string, type: string, label: string, text: string, relation: string, reason: string, replaceable: bool}>
     */
    private static function byRules(string $new, array $candidates): array
    {
        $out = [];
        $digits = ReviewAgentKnowledge::digits($new);
        foreach ($candidates as $c) {
            $theirs = ReviewAgentKnowledge::digits(($c['item']['question'] ?? '').' '.$c['item']['text']);
            if ($c['ratio'] >= 0.6 && $digits === $theirs) {
                $out[] = self::result($c['item'], 'duplicate', __('Dice casi lo mismo.'));
            } elseif ($digits !== '' && $theirs !== '' && $digits !== $theirs && $c['ratio'] >= 0.5) {
                $out[] = self::result($c['item'], 'conflict', __('Habla de lo mismo con otras cifras.'));
            }
        }

        return $out;
    }

    /**
     * @param  array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}  $item
     * @return array{ref: string, type: string, label: string, text: string, relation: string, reason: string, replaceable: bool}
     */
    private static function result(array $item, string $relation, string $reason): array
    {
        return [
            'ref' => $item['ref'], 'type' => $item['type'], 'label' => $item['label'], 'text' => mb_strimwidth($item['text'], 0, 400, '…'),
            'relation' => $relation, 'reason' => $reason, 'replaceable' => in_array($item['type'], ['faq', 'text', 'rule'], true),
        ];
    }

    /** @return list<string> las palabras con contenido, recortadas (como AgentLessons::similar) */
    private static function stems(string $text): array
    {
        return array_values(array_unique(array_map(fn (string $t) => mb_substr($t, 0, 5), KnowledgeText::terms($text))));
    }

    private static function typeName(string $type): string
    {
        return match ($type) {
            'profile' => 'Ficha', 'faq' => 'Pregunta frecuente', 'text' => 'Texto', 'rule' => 'Regla', 'procedure' => 'Procedimiento', default => 'Instrucciones',
        };
    }

    private static function system(): string
    {
        return 'Revisas lo que el dueño de un negocio le quiere enseñar a su asistente de chat, comparado con lo que el asistente ya sabe. '
            .'Para cada parte que ya sabe ([c1], [c2]…), di si lo nuevo «choca» (habla de lo mismo y dice algo distinto: otro precio, otro plazo, '
            .'otra condición, lo contrario), si lo «repite» (dice lo mismo, aunque con otras palabras) o «nada» (es otro tema o se complementan). '
            .'Sé estricto: solo «choca» si de verdad no pueden ser ciertas las dos a la vez. '
            .'motivo: una frase corta para el dueño («Aquí dice que el envío vale $12.000 y lo nuevo dice $15.000»), sin inventar cifras.';
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'resultados' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'item' => ['type' => 'string'],
                            'relacion' => ['type' => 'string', 'enum' => ['choca', 'repite', 'nada']],
                            'motivo' => ['type' => 'string'],
                        ],
                        'required' => ['item', 'relacion', 'motivo'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['resultados'],
            'additionalProperties' => false,
        ];
    }
}
