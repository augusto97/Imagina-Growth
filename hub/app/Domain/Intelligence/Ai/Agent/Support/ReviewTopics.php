<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Inbox\Data\InboundClassification;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use Illuminate\Support\Str;

/**
 * Los temas delicados del revisor (0.22.0, docs/diseno/acciones-revisor.md §3.3): de fábrica `complaint` (queja),
 * `refund` (reembolso), `legal` y `health` (salud), cada uno encendido o no, más hasta 10 propios del negocio.
 *
 * Se detectan de dos formas: (1) el modelo con la herramienta `request_review(topic, why)` (todos los temas encendidos)
 * y (2) un respaldo sin IA en el mensaje que se atiende, por frases claras (`legal`, `refund`) o por la intención
 * `complaint` del clasificador con confianza de 0,8 o más. Salud y los propios, solo por el modelo.
 */
final class ReviewTopics
{
    public const BUILT_IN = ['complaint', 'refund', 'legal', 'health'];

    public const TIMEOUTS = [5, 10, 15, 30, 60];

    public const ON_TIMEOUT = ['handoff', 'send'];

    public const CUSTOM_MAX = 10;

    public const TITLE_MAX = 40;

    public const DESCRIPTION_MAX = 200;

    public const HOLD_TEXT_MAX = 200;

    /** Confianza mínima del clasificador para tomar una queja como tema delicado sin que lo diga el modelo. */
    public const COMPLAINT_CONFIDENCE = 0.8;

    /** Frases claras (sin tildes ni signos, como palabras completas). */
    private const PHRASES = [
        'legal' => ['demanda', 'demandar', 'demandarlos', 'demandarles', 'abogado', 'abogada', 'mi abogado', 'superintendencia', 'sic', 'profeco',
            'denuncia', 'denunciar', 'tutela', 'accion legal', 'acciones legales'],
        'refund' => ['reembolso', 'reembolsen', 'reembolsar', 'devuelvanme el dinero', 'devuelvanme mi dinero', 'devolucion del dinero',
            'devolucion de mi dinero', 'quiero mi plata', 'devuelvanme la plata', 'devuelvanme mi plata'],
    ];

    /** El nombre de un tema de fábrica, para la bandeja, los avisos y «Pruébalo». */
    public static function builtInTitle(string $key): string
    {
        return match ($key) {
            'complaint' => __('Queja'),
            'refund' => __('Reembolso'),
            'legal' => __('Tema legal'),
            'health' => __('Salud'),
            default => $key,
        };
    }

    /** Lo que significa cada tema de fábrica (va en el system, estable). */
    private static function builtInDescription(string $key): string
    {
        return match ($key) {
            'complaint' => 'el cliente reclama o está muy molesto por algo que salió mal',
            'refund' => 'pide que le devuelvan el dinero o un reembolso',
            'legal' => 'menciona demandas, abogados, denuncias, la Superintendencia (SIC), Profeco u otra acción legal',
            'health' => 'pregunta algo de salud: síntomas, medicamentos, dosis, contraindicaciones o un diagnóstico',
            default => '',
        };
    }

    /**
     * Los temas encendidos con su nombre y su descripción (de fábrica y propios).
     *
     * @return list<array{key: string, title: string, description: string}>
     */
    public static function active(AgentSettings $settings): array
    {
        $rules = $settings->reviewRules();
        if (! $rules['enabled']) {
            return [];
        }
        $out = [];
        foreach (self::BUILT_IN as $key) {
            if ($rules['topics'][$key] ?? false) {
                $out[] = ['key' => $key, 'title' => self::builtInTitle($key), 'description' => self::builtInDescription($key)];
            }
        }
        foreach ($rules['custom'] as $c) {
            $out[] = ['key' => $c['key'], 'title' => $c['title'], 'description' => $c['description']];
        }

        return $out;
    }

    /** El nombre de un tema (de fábrica o propio) para mostrar. */
    public static function title(AgentSettings $settings, ?string $key): string
    {
        if ($key === null) {
            return '';
        }
        if (in_array($key, self::BUILT_IN, true)) {
            return self::builtInTitle($key);
        }
        foreach ($settings->reviewRules()['custom'] as $c) {
            if ($c['key'] === $key) {
                return $c['title'];
            }
        }

        return $key;
    }

    /**
     * El tema como lo guardan el turno (`validation.review`) y el evento `review_requested`: la clave y, solo en los
     * propios, su título (los de fábrica los nombra la SPA en su idioma).
     *
     * @return array{topic: string, title?: string}
     */
    public static function describe(AgentSettings $settings, string $key): array
    {
        return ['topic' => $key] + (in_array($key, self::BUILT_IN, true) ? [] : ['title' => self::title($settings, $key)]);
    }

    /**
     * El tema delicado del turno: el que pidió el modelo (si está encendido) o el del respaldo sin IA. Null si el revisor
     * está apagado o no hay tema.
     */
    public static function detect(AgentSettings $settings, ?string $requested, string $text, ?InboundClassification $classification): ?string
    {
        $active = array_column(self::active($settings), 'key');
        if ($active === []) {
            return null;
        }
        if ($requested !== null && in_array($requested, $active, true)) {
            return $requested;
        }
        $normalized = ' '.trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(Str::ascii($text))))).' ';
        foreach (self::PHRASES as $topic => $phrases) {
            if (! in_array($topic, $active, true)) {
                continue;
            }
            foreach ($phrases as $phrase) {
                if (str_contains($normalized, ' '.$phrase.' ')) {
                    return $topic;
                }
            }
        }
        if (in_array('complaint', $active, true) && $classification !== null && $classification->intent === 'complaint'
            && $classification->confidence >= self::COMPLAINT_CONFIDENCE) {
            return 'complaint';
        }

        return null;
    }

    /** El texto que se le manda al cliente mientras el equipo revisa. */
    public static function holdText(AgentSettings $settings): string
    {
        $text = $settings->reviewRules()['hold_text'];

        return $text !== null && $text !== '' ? $text : self::defaultHoldText();
    }

    public static function defaultHoldText(): string
    {
        return __('Déjame revisarlo con el equipo y ya te respondo.');
    }
}
