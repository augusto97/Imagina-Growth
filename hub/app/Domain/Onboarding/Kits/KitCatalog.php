<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Onboarding\Support\Verticals;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Los oficios de «Negocio listo» (0.89.0, docs/diseno/se-mantiene-solo.md §5.2): **la** forma de leer
 * `resources/kits/<clave>.json`. Cómo se escribe uno está en `resources/kits/LEEME.md` y lo que tiene que cumplir lo revisa
 * `tests/Feature/Kits/KitFilesTest.php`; por eso aquí se confía en el archivo.
 *
 * - **Por país:** cualquier parte puede llevar `co`, `mx` o `ve` con lo que cambia ahí, y arriba `mx.words` / `ve.words` con las
 *   palabras que se dicen distinto (enteras, sin tocar las que van en un espacio ni los nombres de herramientas). El texto común lo
 *   leen también los demás países: lo que solo existe en uno («EPS») va en el suyo.
 * - **Los que se ofrecen** son los del tipo de negocio; a uno que vende y presta servicios, también los de tienda.
 */
final class KitCatalog
{
    /** Los países con palabras propias (los demás leen el texto común). */
    public const COUNTRIES = ['CO', 'MX', 'VE'];

    /** Donde hay texto para personas: lo demás (claves, tipos, herramientas) nunca cambia por país. */
    private const TEXT_KEYS = ['name', 'examples', 'summary', 'label', 'question', 'example', 'scope', 'title', 'body', 'trigger', 'steps', 'cautions', 'handoff', 'answer', 'hint',
        'when', 'options', 'ai_hint', 'description', 'offer_when', 'messages', 'text', 'chips'];

    /** @var array<string, array<string, mixed>>|null el archivo tal cual, por clave y en su orden */
    private static ?array $files = null;

    /** @return list<string> las claves, en el orden en que se ofrecen */
    public static function keys(): array
    {
        return array_keys(self::files());
    }

    public static function find(string $key, ?string $country = null): ?Kit
    {
        $raw = self::files()[$key] ?? null;

        return $raw === null ? null : self::fromArray($key, $raw, $country);
    }

    /** @param  array<string, mixed>  $raw  el archivo, leído */
    public static function fromArray(string $key, array $raw, ?string $country = null): Kit
    {
        return self::build($key, self::localize($raw, $country));
    }

    /** @return list<Kit> todos, con las palabras de ese país */
    public static function all(?string $country = null): array
    {
        return array_values(array_filter(array_map(fn (string $key): ?Kit => self::find($key, $country), self::keys())));
    }

    /** ¿Se le ofrece a un negocio de ese tipo? A quien vende y presta servicios, también los de tienda. */
    public static function serves(Kit $kit, string $vertical, string $businessType): bool
    {
        return $kit->vertical === $vertical || ($businessType === 'both' && $kit->vertical === Verticals::STORE);
    }

    /**
     * Cuánto se parece cada uno a este negocio, por su nombre, su web y lo que ya dice su ficha.
     *
     * @param  list<Kit>  $kits
     * @return array<string, int> por la clave del oficio
     */
    public static function scores(Workspace $workspace, array $kits): array
    {
        $draft = AgentConfig::draft($workspace->id)->settings->profileTexts();
        $hosts = DB::table('sites')->where('workspace_id', $workspace->id)->where('status', '!=', 'disconnected')->pluck('host')->all();

        return self::resemblance(implode(' ', [$workspace->name, ...array_map(strval(...), $hosts), $draft['about'] ?? '', $draft['offer'] ?? '']), $kits);
    }

    /**
     * Cuántas palabras de cada oficio salen en un texto. Una larga vale como empiece («odonto» → «odontología»); una de tres letras o
     * menos, entera («spa» no es «Spartan»). El que más tenga es el sugerido; si hay empate o todos están en cero, ninguno
     * (`suggestedKit` en el panel).
     *
     * @param  list<Kit>  $kits
     * @return array<string, int> por la clave del oficio
     */
    public static function resemblance(string $text, array $kits): array
    {
        $text = ' '.self::plainText($text).' ';
        $out = [];
        foreach ($kits as $kit) {
            $out[$kit->key] = count(array_filter(array_map(self::plainText(...), $kit->match),
                fn (string $word): bool => str_contains($text, ' '.$word.(strlen($word) <= 3 ? ' ' : ''))));
        }

        return $out;
    }

    /** Las palabras de un texto separadas por espacios (el punto de una dirección web también las separa). */
    public static function plainText(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($text))));
    }

    /** @return array<string, array<string, mixed>> */
    private static function files(): array
    {
        if (self::$files !== null) {
            return self::$files;
        }
        $files = [];
        foreach (glob(resource_path('kits/*.json')) ?: [] as $path) {
            $raw = json_decode((string) file_get_contents($path), true);
            if (! is_array($raw)) {
                throw new RuntimeException('El oficio '.basename($path).' no es un JSON válido.');
            }
            $files[basename($path, '.json')] = $raw;
        }
        uksort($files, fn (string $a, string $b): int => [(int) ($files[$a]['position'] ?? 999), $a] <=> [(int) ($files[$b]['position'] ?? 999), $b]);

        return self::$files = $files;
    }

    /**
     * Lo común con lo que cambia en ese país encima.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function localize(array $raw, ?string $country): array
    {
        $code = in_array($country, self::COUNTRIES, true) ? strtolower($country) : null;
        $words = $code !== null ? (array) ($raw[$code]['words'] ?? []) : [];
        // Las frases largas primero: «en arriendo» cambia antes que «arriendo».
        uksort($words, fn ($a, $b): int => mb_strlen((string) $b) <=> mb_strlen((string) $a));

        /** @var array<string, mixed> $out */
        $out = self::variant($raw, $code, array_map(strval(...), $words));

        return $out;
    }

    /** @param  array<string, string>  $words */
    private static function variant(mixed $value, ?string $code, array $words, bool $isText = false): mixed
    {
        if (is_string($value)) {
            return $isText && $words !== [] ? self::swap($value, $words) : $value;
        }
        if (! is_array($value)) {
            return $value;
        }
        if ($code !== null && is_array($value[$code] ?? null)) {
            $value = array_replace($value, array_diff_key($value[$code], ['words' => true]));
        }
        $out = [];
        foreach (array_diff_key($value, array_flip(array_map(strtolower(...), self::COUNTRIES))) as $key => $item) {
            $out[$key] = self::variant($item, $code, $words, is_string($key) ? in_array($key, self::TEXT_KEYS, true) : $isText);
        }

        return $out;
    }

    /** @param  array<string, string>  $words */
    private static function swap(string $text, array $words): string
    {
        $pattern = implode('|', array_map(fn (string $w): string => preg_quote($w, '/'), array_map(strval(...), array_keys($words))));
        $map = array_change_key_case($words, CASE_LOWER);

        return (string) preg_replace_callback('/(?<![\p{L}\p{N}_\[])(?:'.$pattern.')(?![\p{L}\p{N}_\]])/iu', function (array $m) use ($map): string {
            $to = $map[mb_strtolower($m[0])] ?? $m[0];
            $first = mb_substr($m[0], 0, 1);

            return $first !== mb_strtolower($first) ? mb_strtoupper(mb_substr($to, 0, 1)).mb_substr($to, 1) : $to;
        }, $text);
    }

    /** @param  array<string, mixed>  $raw */
    private static function build(string $key, array $raw): Kit
    {
        $agent = (array) ($raw['agent'] ?? []);

        return new Kit(
            key: $key,
            name: (string) ($raw['name'] ?? $key),
            icon: (string) ($raw['icon'] ?? 'store'),
            vertical: (string) ($raw['vertical'] ?? Verticals::OTHER),
            position: (int) ($raw['position'] ?? 999),
            match: self::strings($raw['match'] ?? []),
            search: self::strings($raw['search'] ?? []),
            examples: (string) ($raw['examples'] ?? ''),
            summary: (string) ($raw['summary'] ?? ''),
            blanks: array_map(fn (array $b): array => ['key' => (string) $b['key'], 'label' => (string) $b['label'], 'question' => (string) $b['question'],
                'example' => (string) ($b['example'] ?? ''), 'profile' => (string) $b['profile'], 'chips' => self::strings($b['chips'] ?? [])], self::rows($raw, 'blanks')),
            agent: [
                'personality' => array_map(strval(...), (array) ($agent['personality'] ?? [])),
                'scope' => self::text($agent['scope'] ?? null),
                'sections' => array_map(fn (array $s): array => ['key' => (string) $s['key'], 'title' => (string) $s['title'], 'body' => implode("\n", self::strings($s['body'] ?? []))],
                    self::rows($agent, 'sections')),
            ],
            procedures: array_map(fn (array $p): array => ['key' => (string) $p['key'], 'name' => (string) $p['name'], 'trigger' => (string) $p['trigger'],
                'steps' => self::numbered(self::strings($p['steps'] ?? [])), 'cautions' => self::text($p['cautions'] ?? null), 'handoff' => self::text($p['handoff'] ?? null),
                'tools' => self::strings($p['tools'] ?? []), 'example' => self::text($p['example'] ?? null), 'same_as' => self::strings($p['same_as'] ?? [])], self::rows($raw, 'procedures')),
            faqs: array_map(fn (array $f): array => ['question' => (string) $f['question'], 'answer' => self::text($f['answer'] ?? null), 'hint' => self::text($f['hint'] ?? null)], self::rows($raw, 'faqs')),
            pipeline: self::pipeline($raw['pipeline'] ?? null),
            labels: array_map(fn (array $l): array => ['name' => (string) $l['name'], 'when' => (string) ($l['when'] ?? '')], self::rows($raw, 'labels')),
            fields: array_map(fn (array $f): array => ['label' => (string) $f['label'], 'type' => (string) ($f['type'] ?? 'text'),
                'options' => is_array($f['options'] ?? null) ? self::strings($f['options']) : null, 'sensitive' => (bool) ($f['sensitive'] ?? false),
                'ai_fill' => (bool) ($f['ai_fill'] ?? false), 'ai_hint' => self::text($f['ai_hint'] ?? null)], self::rows($raw, 'fields')),
            flows: self::strings($raw['flows'] ?? []),
            templates: self::strings($raw['templates'] ?? []),
            services: array_map(fn (array $s): array => ['name' => (string) $s['name'], 'description' => self::text($s['description'] ?? null), 'duration_min' => (int) $s['duration_min'],
                'location' => (string) ($s['location'] ?? 'onsite'), 'offer_when' => self::text($s['offer_when'] ?? null)], self::rows($raw, 'services')),
            quickReplies: array_map(fn (array $q): array => ['shortcut' => (string) $q['shortcut'], 'title' => (string) $q['title'], 'body' => (string) $q['body']], self::rows($raw, 'quick_replies')),
            tests: array_map(self::test(...), self::rows($raw, 'tests')),
        );
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array{name: string, messages: list<string>, criteria: list<array{kind: string, text: string}>, situation: array<string, string>|null, expect: array{handoff?: bool, procedure?: string, tools?: list<string>}}
     */
    private static function test(array $t): array
    {
        $expect = [];
        $raw = (array) ($t['expect'] ?? []);
        if (isset($raw['handoff'])) {
            $expect['handoff'] = (bool) $raw['handoff'];
        }
        if (isset($raw['procedure'])) {
            $expect['procedure'] = (string) $raw['procedure'];
        }
        if (isset($raw['tools'])) {
            $expect['tools'] = self::strings($raw['tools']);
        }

        return ['name' => (string) $t['name'], 'messages' => self::strings($t['messages'] ?? []),
            'criteria' => array_map(fn (array $c): array => ['kind' => (string) $c['kind'], 'text' => (string) $c['text']], self::rows($t, 'criteria')),
            'situation' => is_array($t['situation'] ?? null) ? array_map(strval(...), $t['situation']) : null, 'expect' => $expect];
    }

    /** @return array{name: string, stages: list<array{key: string, label: string, kind: string}>}|null */
    private static function pipeline(mixed $raw): ?array
    {
        return ! is_array($raw) ? null : ['name' => (string) ($raw['name'] ?? ''),
            'stages' => array_map(fn (array $s): array => ['key' => (string) $s['key'], 'label' => (string) $s['label'], 'kind' => (string) ($s['kind'] ?? 'open')], self::rows($raw, 'stages'))];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<array<string, mixed>>
     */
    private static function rows(array $raw, string $key): array
    {
        return array_values(array_filter((array) ($raw[$key] ?? []), is_array(...)));
    }

    /** @return list<string> */
    private static function strings(mixed $raw): array
    {
        return array_values(array_map(fn ($v): string => (string) $v, (array) $raw));
    }

    private static function text(mixed $raw): ?string
    {
        return is_string($raw) && trim($raw) !== '' ? $raw : null;
    }

    /** @param  list<string>  $steps */
    private static function numbered(array $steps): string
    {
        return implode("\n", array_map(fn (string $step, int $i): string => ($i + 1).'. '.$step, $steps, array_keys($steps)));
    }
}
