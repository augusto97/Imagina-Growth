<?php

declare(strict_types=1);

namespace App\Domain\Surveys\Support;

use App\Domain\Surveys\Actions\HdyhauSurvey;
use App\Domain\Surveys\Models\SurveyDefinition;
use App\Domain\Surveys\Models\SurveyResponse;
use App\Support\Pii\Pii;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lo que la gente respondió en «¿Cómo nos conociste?», con las palabras del negocio (0.84.0): la clave de una opción
 * («tienda_fisica») nunca sale a la vista, tampoco si la opción ya no está. Lo que escriben en «Otro» se lee junto,
 * sin los correos ni los teléfonos que alguien haya puesto ahí.
 */
final class HdyhauAnswers
{
    /** Clave de la respuesta libre (PublicWidgetsController). */
    public const OTHER = 'otro';

    /** Cuántas respuestas libres se leen y cuántas distintas se muestran. */
    private const READ = 500;

    public const SHOWN = 30;

    /** Cuántas opciones quitadas se recuerdan. */
    private const RETIRED = 60;

    /**
     * El texto de cada respuesta: las opciones de hoy, las que el negocio quitó y las de fábrica.
     *
     * @return array<string, string>
     */
    public static function labels(string $workspaceId): array
    {
        $raw = DB::table('survey_definitions')->where('workspace_id', $workspaceId)->where('kind', 'hdyhau')->value('questions');
        $q = is_string($raw) ? (array) json_decode($raw, true) : [];
        $labels = [];
        foreach ([HdyhauSurvey::defaults()['options'], (array) ($q['retired'] ?? []), (array) ($q['options'] ?? [])] as $options) {
            foreach ($options as $option) {
                if (is_array($option) && is_string($option['key'] ?? null) && is_string($option['label'] ?? null) && $option['label'] !== '') {
                    $labels[$option['key']] = $option['label'];
                }
            }
        }

        return [self::OTHER => is_string($q['other_label'] ?? null) && $q['other_label'] !== '' ? $q['other_label'] : __('Otro')] + $labels;
    }

    /**
     * Una respuesta para leer: el texto de su opción y, en «Otro», lo que escribió la persona.
     *
     * @param  array<string, string>  $labels  self::labels()
     */
    public static function text(array $labels, mixed $answer, mixed $other = null): ?string
    {
        if (! is_string($answer) || $answer === '') {
            return null;
        }
        $label = $labels[$answer] ?? Str::ucfirst(str_replace('_', ' ', $answer));
        $other = $answer === self::OTHER && is_string($other) ? self::clean($other) : '';

        return $other === '' ? $label : $label.': '.$other;
    }

    /**
     * Las opciones que ya no están en la encuesta, para que lo que se respondió con ellas se siga leyendo.
     *
     * @param  array<string, mixed>  $before  las preguntas guardadas
     * @param  list<array{key: string, label: string}>  $options  las opciones nuevas
     * @return list<array{key: string, label: string}>
     */
    public static function retired(array $before, array $options): array
    {
        $now = array_column($options, 'key');
        $gone = [];
        foreach ([...(array) ($before['retired'] ?? []), ...(array) ($before['options'] ?? [])] as $option) {
            if (is_array($option) && is_string($option['key'] ?? null) && is_string($option['label'] ?? null) && ! in_array($option['key'], $now, true)) {
                $gone[$option['key']] = ['key' => $option['key'], 'label' => $option['label']];
            }
        }

        return array_slice(array_values($gone), -self::RETIRED);
    }

    /**
     * Lo que escribieron en «Otro», lo más repetido primero: dos respuestas que solo cambian en mayúsculas, tildes o
     * espacios son la misma.
     *
     * @return list<array{text: string, count: int, last_at: string|null}>
     */
    public static function others(SurveyDefinition $survey): array
    {
        $groups = [];
        $rows = SurveyResponse::query()->where('survey_id', $survey->id)->where('answer', self::OTHER)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::READ)->get(['answers', 'created_at']);
        foreach ($rows as $row) {
            $text = self::clean((string) ($row->answers['other'] ?? ''));
            if ($text === '') {
                continue;
            }
            $key = Str::lower(Str::ascii($text));
            $groups[$key] ??= ['text' => $text, 'count' => 0, 'last_at' => $row->created_at?->toIso8601String()];
            $groups[$key]['text'] = $text; // la primera persona que lo dijo manda en cómo se escribe
            $groups[$key]['count']++;
        }
        usort($groups, fn (array $a, array $b): int => [$b['count'], $b['last_at']] <=> [$a['count'], $a['last_at']]);

        return array_slice($groups, 0, self::SHOWN);
    }

    private static function clean(string $text): string
    {
        return trim(Pii::scrub((string) preg_replace('/\s+/u', ' ', $text)));
    }
}
