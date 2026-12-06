<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Revisar» las instrucciones (0.17.0, inteligencia.md §6.14): marca lo que choca o está roto en cada sección del
 * borrador y propone cómo arreglarlo.
 *
 * - Roto (con reglas, sin IA): algo por completar entre [corchetes], una sección demasiado corta para entenderla, dos
 *   secciones que dicen casi lo mismo (juntarlas) y pasos numerados que funcionan mejor como procedimiento.
 * - Choques con lo que ya sabe (la ficha, la biblioteca, las reglas aprendidas, las otras secciones y los procedimientos):
 *   `CheckKnowledgeConflicts`, la misma revisión de «Esto choca con algo que ya sabe».
 */
final class ReviewInstructions
{
    /** Una sección con menos caracteres no le dice al agente qué hacer. */
    private const MIN_CHARS = 25;

    public function __construct(private readonly CheckKnowledgeConflicts $conflicts) {}

    /**
     * @return list<array{key: string, title: string, issues: list<array{kind: string, fix: string, text?: string, ref?: string, label?: string, other?: string}>}>
     */
    public function handle(Workspace $workspace, AgentSettings $settings): array
    {
        $sections = $settings->instructionSections();
        $words = [];
        foreach ($sections as $s) {
            $words[$s['key']] = array_values(array_unique(array_filter(explode(' ', KnowledgeText::normalize($s['body'])), fn (string $w) => mb_strlen($w) > 3)));
        }
        $out = [];
        foreach ($sections as $i => $section) {
            $issues = [];
            $placeholders = AgentProcedure::placeholdersIn($section['title'].' '.$section['body']);
            if ($placeholders !== []) {
                $issues[] = ['kind' => 'placeholder', 'fix' => __('Completa lo que está entre corchetes: :list.', ['list' => implode(', ', $placeholders)])];
            }
            if (mb_strlen($section['body']) < self::MIN_CHARS) {
                $issues[] = ['kind' => 'too_short', 'fix' => __('Es muy corta para que el agente la entienda: di qué debe hacer y en qué casos.')];
            }
            foreach (array_slice($sections, 0, $i) as $other) {
                if (self::overlap($words[$section['key']], $words[$other['key']]) >= 0.7) {
                    $issues[] = ['kind' => 'duplicate', 'fix' => __('Dice casi lo mismo que «:other»: júntalas en una sola sección.', ['other' => $other['title']]), 'other' => $other['key']];
                }
            }
            if (preg_match_all('/^\s*\d+[.)]\s+/mu', $section['body']) >= 3) {
                $issues[] = ['kind' => 'procedure', 'fix' => __('Tiene pasos para una situación concreta: funciona mejor como procedimiento («Cuando… / Haz… / Cuidado con…»), así el agente solo lo lee cuando hace falta.')];
            }
            foreach ($this->conflicts->handle($workspace, $section['body'], null, 'instructions:'.$section['key']) as $c) {
                if (str_starts_with($c['ref'], 'instructions:') && ! in_array(substr($c['ref'], 13), array_column($sections, 'key'), true)) {
                    continue; // una sección publicada que el borrador ya quitó
                }
                $issues[] = ['kind' => $c['relation'] === 'conflict' ? 'conflict' : 'duplicate_knowledge', 'ref' => $c['ref'], 'label' => $c['label'], 'text' => $c['text'],
                    'fix' => $c['relation'] === 'conflict'
                        ? __('Choca con «:label»: :reason Deja una sola versión: cambia esta sección o esa parte.', ['label' => $c['label'], 'reason' => rtrim($c['reason'], '.').'.'])
                        : __('Ya está en «:label»: quítalo de aquí para que no se contradigan si cambias una.', ['label' => $c['label']])];
            }
            $out[] = ['key' => $section['key'], 'title' => $section['title'], 'issues' => $issues];
        }

        return $out;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function overlap(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }

        return count(array_intersect($a, $b)) / min(count($a), count($b));
    }
}
