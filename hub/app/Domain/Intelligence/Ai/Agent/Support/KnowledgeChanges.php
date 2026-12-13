<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;

/**
 * **La** regla de un cambio en lo que sabe el agente (0.14.0, sacada de ReviewAgentKnowledge en la 0.38.0 para que la
 * usen también «Entrenar» y lo que se manda a revisión): editar o borrar una parte que se puede cambiar, o crear una
 * pregunta frecuente, una regla o una parte de la ficha, dentro de los topes. Lo aplica ApplyKnowledgeChanges.
 *
 * Forma de un cambio: `op` (`edit`, `delete`, `create`), `ref` (al editar o borrar: `profile:<clave>`,
 * `instructions:<clave>`, `kns_…`, `agl_…`), `target` (al crear: `faq`, `rule`, `profile`), `key` (la parte de la
 * ficha), `question` y `text`.
 */
final class KnowledgeChanges
{
    public const FAQ_QUESTION_MAX = 500;

    public const FAQ_ANSWER_MAX = 5000;

    /**
     * Un cambio posible o null.
     *
     * @param  array<string, mixed>  $c
     * @param  list<string>|null  $refs  lo que puede tocar (null = cualquier parte de `$byRef`)
     * @param  array<string, array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>  $byRef
     * @return array<string, string>|null
     */
    public static function valid(array $c, ?array $refs, array $byRef): ?array
    {
        $op = (string) ($c['op'] ?? '');
        $text = trim((string) ($c['text'] ?? ''));
        $question = trim((string) ($c['question'] ?? ''));
        if ($op === 'create') {
            $target = (string) ($c['target'] ?? '');

            return match (true) {
                $target === 'faq' && $question !== '' && $text !== '' && mb_strlen($question) <= self::FAQ_QUESTION_MAX
                    && mb_strlen($text) <= self::FAQ_ANSWER_MAX => ['op' => 'create', 'target' => 'faq', 'question' => $question, 'text' => $text],
                $target === 'rule' && $text !== '' && mb_strlen($text) <= AgentLesson::MAX_CHARS => ['op' => 'create', 'target' => 'rule', 'text' => $text],
                $target === 'profile' && $text !== '' && in_array((string) ($c['key'] ?? ''), AgentSettings::PROFILE_KEYS, true)
                    && KnowledgeText::wordCount($text) <= KnowledgeLimits::profileWords() => ['op' => 'create', 'target' => 'profile', 'key' => (string) $c['key'], 'text' => $text],
                default => null,
            };
        }
        $ref = (string) ($c['ref'] ?? '');
        $item = $byRef[$ref] ?? null;
        if ($item === null || ($refs !== null && ! in_array($ref, $refs, true)) || ! $item['editable']) {
            return null;
        }
        if ($op === 'delete') {
            return ['op' => 'delete', 'ref' => $ref];
        }
        if ($op !== 'edit' || $text === '') {
            return null;
        }
        $fits = match ($item['type']) {
            'rule' => mb_strlen($text) <= AgentLesson::MAX_CHARS,
            'faq' => mb_strlen($text) <= self::FAQ_ANSWER_MAX && mb_strlen($question) <= self::FAQ_QUESTION_MAX,
            'profile' => KnowledgeText::wordCount($text) <= KnowledgeLimits::profileWords(),
            'instructions' => mb_strlen($text) <= AgentSettings::SECTION_MAX,
            'text' => mb_strlen($text) <= KnowledgeInventory::EDITABLE_TEXT_CHARS * 2,
            default => false,
        };
        // Editar para dejar lo mismo no es un cambio.
        $same = KnowledgeText::normalize($text) === KnowledgeText::normalize($item['text'])
            && ($question === '' || KnowledgeText::normalize($question) === KnowledgeText::normalize((string) $item['question']));
        if (! $fits || $same) {
            return null;
        }

        return array_filter(['op' => 'edit', 'ref' => $ref, 'question' => $item['type'] === 'faq' && $question !== '' ? $question : null, 'text' => $text], fn ($v) => $v !== null);
    }

    /**
     * Las partes que tocan unos cambios (las que se editan o se borran).
     *
     * @param  list<array<string, string>>  $changes
     * @return list<string>
     */
    public static function refs(array $changes): array
    {
        return array_values(array_unique(array_filter(array_map(fn (array $c) => (string) ($c['ref'] ?? ''), $changes), fn (string $r) => $r !== '')));
    }
}
