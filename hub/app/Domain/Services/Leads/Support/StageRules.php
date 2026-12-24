<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Services\Leads\Close\StageAsks;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use Carbon\CarbonInterface;

/**
 * El agente por etapa del embudo (0.46.0, modulos.md M18): **la** forma de `lead_pipelines.stage_rules`. Cada etapa
 * abierta puede tener lo que hace la IA ahí (`goal`), las preguntas que hace en orden (`questions`), cuándo pasa a esa
 * etapa (`advance_when`, lo lee la herramienta `move_lead_stage`) y a los cuántos días un lead está quieto en ella
 * (`stale_days`). `qualified` es la etapa que cuenta como «lead calificado» para Meta (`Jobs\SendQualifiedLead`): sin
 * elegir, la de clave `qualified` si existe; `none` la apaga.
 *
 * Ganado y perdido no llevan reglas: ahí la IA no trabaja la venta y nunca mueve a esas etapas.
 *
 * `asks` (0.92.0) son los datos que pide cada etapa a quien mueve el lead: su forma y sus reglas son de `Close\StageAsks`; aquí se conservan.
 *
 * @phpstan-import-type Ask from StageAsks
 *
 * @phpstan-type Rule array{goal: string|null, questions: list<string>, advance_when: string|null, stale_days: int|null}
 * @phpstan-type Stored array{stages: array<string, Rule>, qualified?: string, asks?: array<string, list<Ask>>}
 */
final class StageRules
{
    public const GOAL_MAX = 1200;

    public const QUESTIONS_MAX = 20;

    public const QUESTION_MAX = 200;

    public const ADVANCE_MAX = 300;

    public const STALE_MAX = 90;

    /** Sin etapa de lead calificado (elegido por el dueño). */
    public const NONE = 'none';

    /** La etapa calificada por defecto: la del embudo simple (`LeadDefaults::STAGES`). */
    public const DEFAULT_QUALIFIED = 'qualified';

    /** @return Rule */
    public static function blank(): array
    {
        return ['goal' => null, 'questions' => [], 'advance_when' => null, 'stale_days' => null];
    }

    /**
     * Limpia lo guardado o lo que llega de la pantalla: solo etapas abiertas que existen, textos sin espacios dobles y con
     * su largo, preguntas sin vacías ni repetidas y los días entre 1 y `STALE_MAX`. Una etapa sin nada no se guarda.
     *
     * @param  list<array{key: string, label: string, kind: string}>  $stages
     * @return Stored
     */
    public static function normalize(mixed $saved, array $stages): array
    {
        $o = is_array($saved) ? $saved : [];
        $open = self::openKeys($stages);
        $out = [];
        $in = is_array($o['stages'] ?? null) ? $o['stages'] : [];
        foreach ($open as $key) {
            $rule = self::rule($in[$key] ?? null);
            if ($rule !== self::blank()) {
                $out[$key] = $rule;
            }
        }
        $result = ['stages' => $out];
        $q = $o['qualified'] ?? null;
        if ($q === self::NONE || (is_string($q) && in_array($q, $open, true))) {
            $result['qualified'] = $q;
        }
        $asks = StageAsks::normalize($o['asks'] ?? null, $stages);
        if ($asks !== []) {
            $result['asks'] = $asks;
        }

        return $result;
    }

    /** @return Rule */
    public static function rule(mixed $raw): array
    {
        $r = is_array($raw) ? $raw : [];
        $questions = [];
        foreach ((array) ($r['questions'] ?? []) as $q) {
            $text = is_string($q) ? self::clean($q, self::QUESTION_MAX) : '';
            if ($text !== '' && ! in_array(mb_strtolower($text), array_map('mb_strtolower', $questions), true)) {
                $questions[] = $text;
            }
        }
        $days = $r['stale_days'] ?? null;
        $days = is_numeric($days) ? (int) $days : null;

        return [
            'goal' => self::text($r['goal'] ?? null, self::GOAL_MAX),
            'questions' => array_slice($questions, 0, self::QUESTIONS_MAX),
            'advance_when' => self::text($r['advance_when'] ?? null, self::ADVANCE_MAX),
            'stale_days' => $days !== null && $days >= 1 ? min($days, self::STALE_MAX) : null,
        ];
    }

    /** @return Stored */
    public static function of(LeadPipeline $pipeline): array
    {
        return self::normalize($pipeline->getAttribute('stage_rules'), $pipeline->stages);
    }

    /** @return Rule las reglas de una etapa (en blanco si no tiene) */
    public static function for(LeadPipeline $pipeline, string $key): array
    {
        return self::of($pipeline)['stages'][$key] ?? self::blank();
    }

    /** La etapa que cuenta como lead calificado, o null si no hay. */
    public static function qualifiedStage(LeadPipeline $pipeline): ?string
    {
        $stored = self::of($pipeline);
        if (array_key_exists('qualified', $stored)) {
            return $stored['qualified'] === self::NONE ? null : $stored['qualified'];
        }

        return in_array(self::DEFAULT_QUALIFIED, self::openKeys($pipeline->stages), true) ? self::DEFAULT_QUALIFIED : null;
    }

    /**
     * Guarda las reglas de una etapa (y, si viene, la etapa calificada) sin tocar las de las demás.
     *
     * @param  Rule  $rule
     * @return Stored
     */
    public static function withStage(LeadPipeline $pipeline, string $key, array $rule, ?bool $qualified = null): array
    {
        $stored = self::of($pipeline);
        $stored['stages'][$key] = self::rule($rule);
        if ($qualified === true) {
            $stored['qualified'] = $key;
        } elseif ($qualified === false && self::qualifiedStage($pipeline) === $key) {
            $stored['qualified'] = self::NONE;
        }

        return self::normalize($stored, $pipeline->stages);
    }

    /**
     * Las reglas que siguen valiendo con otras etapas (editar el embudo): las de las etapas que ya no están o que dejaron
     * de ser abiertas se van, y una etapa calificada que ya no existe vuelve a la de fábrica.
     *
     * @param  list<array{key: string, label: string, kind: string}>  $stages
     * @return Stored|null
     */
    public static function keepFor(LeadPipeline $pipeline, array $stages): ?array
    {
        $stored = self::normalize($pipeline->getAttribute('stage_rules'), $stages);

        return $stored['stages'] === [] && ! isset($stored['qualified']) && ! isset($stored['asks']) ? null : $stored;
    }

    /** ¿El lead lleva en su etapa más días de los que aguanta? Solo leads abiertos y etapas con `stale_days`. */
    public static function isStale(LeadPipeline $pipeline, Lead $lead, CarbonInterface $now): bool
    {
        $days = self::for($pipeline, $lead->stage)['stale_days'];
        $since = self::since($lead);
        if ($days === null || $since === null || ! $lead->isOpen()) {
            return false;
        }

        return $since->lte($now->copy()->subDays($days));
    }

    /** Desde cuándo está en su etapa: el último cambio de etapa o, si nunca cambió, cuando entró. */
    public static function since(Lead $lead): ?CarbonInterface
    {
        return $lead->stage_changed_at ?? $lead->created_at;
    }

    /**
     * Las etapas a las que la IA puede pasar al lead: las abiertas que vienen después de la suya, en orden. Nunca ganado
     * ni perdido (eso lo decide una persona o un pedido pagado) y nunca hacia atrás.
     *
     * @return list<array{key: string, label: string, advance_when: string|null}>
     */
    public static function forward(LeadPipeline $pipeline, string $current): array
    {
        $out = [];
        $after = false;
        $rules = self::of($pipeline)['stages'];
        foreach ($pipeline->stages as $stage) {
            if ($stage['key'] === $current) {
                $after = true;

                continue;
            }
            if ($after && $stage['kind'] === 'open') {
                $out[] = ['key' => $stage['key'], 'label' => $stage['label'], 'advance_when' => $rules[$stage['key']]['advance_when'] ?? null];
            }
        }

        return $out;
    }

    /**
     * Lo que la IA lee de la etapa en el contexto del turno (`AgentContext`): en qué etapa está, qué hace ahí y las
     * preguntas en orden. Vacío si la etapa no tiene nada escrito.
     *
     * @return list<string>
     */
    public static function guide(LeadPipeline $pipeline, string $key): array
    {
        $stage = $pipeline->stage($key);
        if ($stage === null || $stage['kind'] !== 'open') {
            return [];
        }
        $rule = self::for($pipeline, $key);
        if ($rule['goal'] === null && $rule['questions'] === []) {
            return [];
        }
        $lines = ['La persona está en la etapa «'.$stage['label'].'» del embudo de ventas.'];
        if ($rule['goal'] !== null) {
            $lines[] = 'Lo que haces en esta etapa: '.rtrim($rule['goal'], '.').'.';
        }
        if ($rule['questions'] !== []) {
            $numbered = [];
            foreach ($rule['questions'] as $i => $q) {
                $numbered[] = ($i + 1).'. '.$q;
            }
            $lines[] = 'Preguntas de esta etapa, en este orden, una o dos por mensaje y sin sonar a formulario (salta las que ya respondió en el chat): '.implode(' ', $numbered);
        }

        return $lines;
    }

    /**
     * Lo de cada etapa para la pantalla: sus reglas, si es la calificada y si se puede marcar.
     *
     * @return array<string, mixed>
     */
    public static function present(LeadPipeline $pipeline, string $key): array
    {
        $stage = $pipeline->stage($key);
        $open = $stage !== null && $stage['kind'] === 'open';

        return [
            'editable' => $open,
            'qualified' => $open && self::qualifiedStage($pipeline) === $key,
        ] + self::for($pipeline, $key);
    }

    /** @return array{goal: int, questions: int, question: int, advance_when: int, stale_days: int} */
    public static function limits(): array
    {
        return ['goal' => self::GOAL_MAX, 'questions' => self::QUESTIONS_MAX, 'question' => self::QUESTION_MAX, 'advance_when' => self::ADVANCE_MAX, 'stale_days' => self::STALE_MAX];
    }

    /**
     * @param  list<array{key: string, label: string, kind: string}>  $stages
     * @return list<string>
     */
    private static function openKeys(array $stages): array
    {
        return array_values(array_map(fn (array $s) => $s['key'], array_filter($stages, fn (array $s) => ($s['kind'] ?? null) === 'open')));
    }

    private static function text(mixed $raw, int $max): ?string
    {
        $text = is_string($raw) ? self::clean($raw, $max) : '';

        return $text !== '' ? $text : null;
    }

    private static function clean(string $text, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, $max);
    }
}
