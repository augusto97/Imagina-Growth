<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Onboarding\Models\BusinessKit;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;

/**
 * Lo que ya se sabe de «Completa estos 7 datos» (0.89.0), para no preguntar dos veces lo mismo. De dónde sale cada uno, en orden:
 *
 * - `hours`: el horario de «Tu negocio», que el agente ya usa. Se muestra y se cambia allá.
 * - `profile`: esa parte de la ficha del agente (como está en el estudio), si es de un solo dato y cabe en una frase, o el
 *   renglón «Etiqueta: …» que escribió el oficio en una que reúne varios.
 * - `typed`: lo que la persona escribió la última vez que aplicó este oficio (aunque lo haya deshecho).
 * - `question`: lo que respondió en «Por revisar» cuando el agente se lo preguntó.
 * - `business`: la dirección de «Tu negocio».
 *
 * `note` es lo que la ficha ya dice en esa parte cuando no se puede usar como respuesta: ayuda a decidir si hace falta.
 *
 * @phpstan-type Known array{value: string, source: string|null, note: string|null}
 */
final class KitAnswers
{
    /** Lo más largo que se acepta en un dato: entra en medio de una frase. */
    public const MAX = 600;

    private const NOTE_MAX = 160;

    /** @return array<string, Known> por la clave de cada dato */
    public static function known(Workspace $workspace, Kit $kit, ?BusinessKit $row): array
    {
        $saved = ($row ?? BusinessKit::query()->where('kit', $kit->key)->orderByDesc('id')->first())?->values() ?? [];
        $profile = AgentConfig::draft($workspace->id)->settings->profileTexts();
        $answered = self::answered($kit);
        $hours = BusinessHours::of($workspace);
        $out = [];
        foreach ($kit->blanks as $blank) {
            $key = $blank['key'];
            $text = $profile[$blank['profile']] ?? '';
            if ($blank['profile'] === 'hours' && $hours !== null) {
                $out[$key] = ['value' => BusinessHours::describe($hours), 'source' => 'hours', 'note' => null];

                continue;
            }
            $current = self::fromProfile($kit, $blank, $text);
            [$value, $source] = match (true) {
                $current !== '' => [$current, 'profile'],
                ($saved[$key] ?? '') !== '' => [$saved[$key], 'typed'],
                ($answered[$key] ?? '') !== '' => [self::clean($answered[$key]), 'question'],
                $blank['profile'] === 'contact' => [self::clean(BusinessProfile::for($workspace)['address']), 'business'],
                default => ['', null],
            };
            $out[$key] = ['value' => $value, 'source' => $value !== '' ? $source : null,
                'note' => $value === '' && $text !== '' ? mb_strimwidth((string) preg_replace('/\s+/u', ' ', $text), 0, self::NOTE_MAX, '…') : null];
        }

        return $out;
    }

    /** ¿Es el único dato de este oficio que va en esa parte de la ficha? */
    public static function alone(Kit $kit, string $profileKey): bool
    {
        return count(array_filter($kit->blanks, fn (array $b): bool => $b['profile'] === $profileKey)) === 1;
    }

    /**
     * Lo que se guarda de lo que escribió la persona. Los corchetes y las llaves son de los espacios y de las variables de los
     * textos: un dato no puede traerlos.
     */
    public static function clean(string $text): string
    {
        $text = strtr(str_replace("\r", '', $text), ['{{' => '(', '}}' => ')', '{%' => '(', '%}' => ')', '[' => '(', ']' => ')']);
        $text = (string) preg_replace(['/[^\S\n]+/u', '/ ?\n[\s]*/u'], [' ', "\n"], $text);

        return trim(mb_substr(trim($text), 0, self::MAX));
    }

    /** @param  array{key: string, label: string, question: string, example: string, profile: string}  $blank */
    private static function fromProfile(Kit $kit, array $blank, string $text): string
    {
        if ($text === '' || AgentProcedure::placeholdersIn($text) !== []) {
            return '';
        }
        if (self::alone($kit, $blank['profile'])) {
            return mb_strlen($text) <= self::MAX ? self::clean($text) : '';
        }
        $line = preg_match('/^'.preg_quote($blank['label'], '/').':[ \t]*(\S.*)$/mu', $text, $m) === 1 ? $m[1] : '';

        return mb_strlen($line) <= self::MAX ? self::clean($line) : '';
    }

    /** @return array<string, string> lo que el dueño respondió en «Por revisar», por la clave del dato */
    private static function answered(Kit $kit): array
    {
        $hashes = [];
        foreach ($kit->blanks as $blank) {
            $hashes[AgentLessons::hash($blank['question'])] = $blank['key'];
        }
        $out = [];
        foreach (AgentQuestion::query()->whereIn('question_hash', array_keys($hashes))->where('status', 'answered')->where('saved_as', 'profile')->get() as $question) {
            $out[$hashes[$question->question_hash]] = (string) $question->answer;
        }

        return $out;
    }
}
