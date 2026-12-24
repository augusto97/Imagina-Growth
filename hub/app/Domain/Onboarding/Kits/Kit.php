<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

/**
 * Un oficio ya leído (0.89.0, docs/diseno/se-mantiene-solo.md §5.2): el archivo `resources/kits/<clave>.json` con las
 * palabras del país del negocio y lo que faltaba con su valor por defecto. Lo arma solo `KitCatalog`. Los textos conservan
 * sus espacios (`[clave]`): los llena `KitText`.
 */
final readonly class Kit
{
    /**
     * @param  list<string>  $match  palabras para sugerirlo por el nombre del negocio
     * @param  list<string>  $search  las que además lo encuentran en el buscador, y que no alcanzan para sugerirlo («doctor», «bar»)
     * @param  string  $examples  para quién es, como en la lista: «Peluquerías, barberías, uñas y spa»
     * @param  list<array{key: string, label: string, question: string, example: string, profile: string, chips: list<string>}>  $blanks  `chips`: respuestas que se ponen con un toque
     * @param  array{personality: array<string, string>, scope: string|null, sections: list<array{key: string, title: string, body: string}>}  $agent
     * @param  list<array{key: string, name: string, trigger: string, steps: string, cautions: string|null, handoff: string|null, tools: list<string>, example: string|null, same_as: list<string>}>  $procedures  `same_as`: las plantillas del estudio (`ProcedureTemplates`) que sirven para lo mismo
     * @param  list<array{question: string, answer: string|null, hint: string|null}>  $faqs
     * @param  array{name: string, stages: list<array{key: string, label: string, kind: string}>}|null  $pipeline
     * @param  list<array{name: string, when: string}>  $labels
     * @param  list<array{label: string, type: string, options: list<string>|null, sensitive: bool, ai_fill: bool, ai_hint: string|null}>  $fields
     * @param  list<string>  $flows
     * @param  list<string>  $templates
     * @param  list<array{name: string, description: string|null, duration_min: int, location: string, offer_when: string|null}>  $services
     * @param  list<array{shortcut: string, title: string, body: string}>  $quickReplies
     * @param  list<array{name: string, messages: list<string>, criteria: list<array{kind: string, text: string}>, situation: array<string, string>|null, expect: array{handoff?: bool, procedure?: string, tools?: list<string>}}>  $tests
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $icon,
        public string $vertical,
        public int $position,
        public array $match,
        public array $search,
        public string $examples,
        public string $summary,
        public array $blanks,
        public array $agent,
        public array $procedures,
        public array $faqs,
        public ?array $pipeline,
        public array $labels,
        public array $fields,
        public array $flows,
        public array $templates,
        public array $services,
        public array $quickReplies,
        public array $tests,
    ) {}

    /** @return array<string, string> clave del dato → cómo se llama (lo que se ve entre corchetes mientras falta) */
    public function labelsOfBlanks(): array
    {
        return array_column($this->blanks, 'label', 'key');
    }

    /** @return array{key: string, label: string, question: string, example: string, profile: string, chips: list<string>}|null */
    public function blank(string $key): ?array
    {
        foreach ($this->blanks as $blank) {
            if ($blank['key'] === $key) {
                return $blank;
            }
        }

        return null;
    }

    /**
     * Cómo escribiría un cliente de verdad de ese oficio: los primeros mensajes de las pruebas, para probar al agente con un toque.
     *
     * @return list<string>
     */
    public function practice(int $max = 4): array
    {
        return array_slice(array_values(array_filter(array_map(fn (array $t): string => $t['messages'][0] ?? '', $this->tests))), 0, $max);
    }
}
