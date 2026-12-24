<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Contacts\Models\ContactField;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;

/**
 * El juego de datos que la app propone para cada etapa (0.92.0, docs/diseno/venta-en-el-chat.md §3), según lo que se hace en ella y el tipo de
 * negocio. Solo se propone: nada se prende hasta que alguien lo guarda. Pocos por etapa, y pocos obligatorios: lo que de verdad hace falta
 * para dar ese paso.
 *
 * La etapa se reconoce por su clave (las de fábrica de cada tipo de negocio y de cada oficio) o, si la creó el negocio, por su nombre.
 */
final class AskSuggestions
{
    /** Conversar: saber qué quiere. */
    private const TALK = ['contacted', 'qualified', 'info_sent', 'trial', 'evaluating', 'choosing'];

    /** Con una fecha: para qué es y cuándo. */
    private const DATED = ['meeting', 'appointment', 'visit', 'inspection', 'exams'];

    /** Ya se vieron: qué necesita y qué sigue. */
    private const SEEN = ['attended', 'visited'];

    /** Con un valor sobre la mesa. */
    private const MONEY = ['proposal', 'quoted', 'offer', 'negotiation', 'deposit', 'reserved', 'plan'];

    /** Ya se está haciendo. */
    private const WORK = ['in_progress', 'in_repair', 'treatment'];

    private const NAMES = [
        'money' => ['propuesta', 'cotiza', 'presupuest', 'oferta', 'negocia', 'anticipo', 'abono', 'separ', 'reserv', 'plan'],
        'dated' => ['cita', 'visita', 'reunion', 'demo', 'agenda', 'prueba', 'llamada'],
        'talk' => ['contact', 'conversa', 'interes', 'califica', 'informa', 'evalu', 'seguimiento', 'eligiendo'],
        'work' => ['proceso', 'produccion', 'trabajo', 'reparacion', 'tratamiento', 'ejecucion'],
    ];

    /** Campos propios que se proponen «por si lo sabes» donde se conversa. */
    private const CUSTOM = 2;

    /**
     * @param  list<ContactField>  $custom
     * @return array<string, list<array{field: string, must: bool}>> por la clave de la etapa, solo las que tienen algo que proponer
     */
    public static function for(LeadPipeline $pipeline, ?string $vertical, array $custom): array
    {
        $first = Pipelines::firstOpen($pipeline);
        $out = [];
        foreach ($pipeline->stages as $stage) {
            $asks = $stage['key'] === $first || $stage['kind'] === 'lost' ? [] : self::asks($stage['kind'] === 'won' ? 'won' : self::role($stage['key'], $stage['label']), $vertical, $custom);
            if ($asks !== []) {
                $out[$stage['key']] = array_map(fn (string $field, bool $must) => ['field' => $field, 'must' => $must], array_keys($asks), array_values($asks));
            }
        }

        return $out;
    }

    /** @return 'talk'|'dated'|'seen'|'money'|'work'|null */
    private static function role(string $key, string $label): ?string
    {
        foreach (['talk' => self::TALK, 'dated' => self::DATED, 'seen' => self::SEEN, 'money' => self::MONEY, 'work' => self::WORK] as $role => $keys) {
            if (in_array($key, $keys, true)) {
                return $role;
            }
        }
        $name = LeadBrief::normalize($label);
        foreach (self::NAMES as $role => $words) {
            foreach ($words as $word) {
                if (str_contains($name, $word)) {
                    return $role;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<ContactField>  $custom
     * @return array<string, bool> el dato y si es obligatorio
     */
    private static function asks(?string $role, ?string $vertical, array $custom): array
    {
        $talk = match ($vertical) {
            'store' => ['need' => true, 'city' => false],
            'real_estate' => ['budget' => true, 'need' => true, 'city' => false, 'timing' => false],
            'hospitality' => ['need' => true, 'timing' => true],
            'education' => ['need' => true, 'timing' => false],
            'automotive' => ['need' => true, 'budget' => false],
            'b2b' => ['need' => true, 'budget' => false, 'timing' => false],
            default => ['need' => true, 'timing' => false],
        };
        $own = [];
        foreach (array_slice(array_values(array_filter($custom, fn (ContactField $f) => ! $f->is_sensitive)), 0, self::CUSTOM) as $field) {
            $own[StageAsks::CUSTOM.$field->key] = false;
        }

        return match ($role) {
            'talk' => $talk + $own,
            'dated' => ['service' => true, 'next_step' => false],
            'seen' => ['need' => true, 'next_step' => true],
            'money' => ['value' => true, 'service' => true, 'timing' => false],
            'work' => ['value' => true, 'service' => true],
            'won' => ['value' => true],
            default => [],
        };
    }
}
