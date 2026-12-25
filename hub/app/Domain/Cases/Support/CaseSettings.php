<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Los ajustes de los casos, en `workspaces.settings.cases` (0.91.0, docs/diseno/casos-pqr-ayuda.md §2): qué tipos usa el negocio y en
 * cuántos días hábiles responde cada uno, quién los recibe, los pasos de una devolución o una garantía, la plantilla de WhatsApp para avisar,
 * si dejan de llegar promociones mientras hay un reclamo y si «Casos» sale en el menú antes del primero. Lo que no se ha tocado sigue lo de por
 * defecto.
 *
 * @phpstan-type Settings array{kinds: array<string, array{on: bool, days: int}>, owner: string|null, team: string|null, steps: array<string, list<string>>, template: string|null, quiet: bool, menu: bool}
 */
final class CaseSettings
{
    /** Días hábiles para responder si el negocio no ha elegido otros. En Colombia, los que da la ley (`CaseDeadline::LEGAL`). */
    public const DAYS = 10;

    public const MAX_DAYS = 60;

    public const MAX_STEPS = 8;

    public const MAX_STEP = 80;

    /** Los tipos que llevan lista de pasos. */
    public const WITH_STEPS = ['return', 'warranty'];

    /** @return Settings */
    public static function defaults(Workspace $workspace): array
    {
        $days = CaseDeadline::LEGAL[strtoupper((string) $workspace->country)] ?? self::DAYS;
        $kinds = [];
        foreach (SupportCase::KINDS as $kind) {
            // Un negocio de servicios no recibe devoluciones: lo prende si las necesita.
            $kinds[$kind] = ['on' => $kind !== 'return' || self::sells($workspace), 'days' => $days];
        }

        return [
            'kinds' => $kinds,
            'owner' => null,     // a quién le llegan (ID de usuario) o a qué equipo; sin ninguno, a quien lo abre
            'team' => null,
            'steps' => [
                'return' => [(string) __('Recibimos el producto'), (string) __('Lo revisamos'), (string) __('Devolvemos el dinero o enviamos el cambio')],
                'warranty' => [(string) __('Recibimos el producto'), (string) __('Lo revisamos'), (string) __('Lo arreglamos o lo cambiamos'), (string) __('Listo para entregar')],
            ],
            'template' => null,  // la plantilla aprobada de «Novedad de tu caso» (`tpl_…`)
            'quiet' => true,     // sin promociones mientras tenga abierta una queja, un reclamo, una devolución o una garantía
            'menu' => false,     // «Casos» en el menú aunque todavía no haya ninguno (con el primero sale solo)
        ];
    }

    /** @return Settings */
    public static function for(Workspace $workspace): array
    {
        $saved = (array) (($workspace->settings ?? [])['cases'] ?? []);
        $defaults = self::defaults($workspace);
        $settings = array_replace($defaults, array_intersect_key($saved, $defaults));
        foreach ($defaults['kinds'] as $kind => $rule) {
            $own = (array) ($saved['kinds'][$kind] ?? []);
            $settings['kinds'][$kind] = ['on' => (bool) ($own['on'] ?? $rule['on']), 'days' => max(1, min(self::MAX_DAYS, (int) ($own['days'] ?? $rule['days'])))];
        }
        foreach (self::WITH_STEPS as $kind) {
            $settings['steps'][$kind] = array_values(array_map('strval', (array) ($saved['steps'][$kind] ?? $defaults['steps'][$kind])));
        }

        /** @var Settings $settings */
        return $settings;
    }

    /** @return list<string> los tipos que usa el negocio, en su orden */
    public static function kinds(Workspace $workspace): array
    {
        return array_keys(array_filter(self::for($workspace)['kinds'], fn (array $rule): bool => $rule['on']));
    }

    /**
     * Los pasos con los que empieza un caso de ese tipo; null si no lleva.
     *
     * @return list<array{key: string, label: string, done_at: null, by: null}>|null
     */
    public static function steps(Workspace $workspace, string $kind): ?array
    {
        $labels = in_array($kind, self::WITH_STEPS, true) ? self::for($workspace)['steps'][$kind] : [];

        return $labels === [] ? null : array_map(fn (string $label, int $i): array => ['key' => 's'.($i + 1), 'label' => $label, 'done_at' => null, 'by' => null], $labels, array_keys($labels));
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        $rules = [
            'kinds' => ['sometimes', 'array:'.implode(',', SupportCase::KINDS)],
            'owner' => ['sometimes', 'nullable', 'string', 'max:40'],
            'team' => ['sometimes', 'nullable', 'string', 'max:40'],
            'steps' => ['sometimes', 'array:'.implode(',', self::WITH_STEPS)],
            'steps.*' => ['array', 'list', 'max:'.self::MAX_STEPS],
            'steps.*.*' => ['required', 'string', 'max:'.self::MAX_STEP],
            'template' => ['sometimes', 'nullable', 'string', 'max:40'],
            'quiet' => ['sometimes', 'boolean'],
            'menu' => ['sometimes', 'boolean'],
        ];
        foreach (SupportCase::KINDS as $kind) {
            $rules['kinds.'.$kind.'.on'] = ['sometimes', 'boolean'];
            $rules['kinds.'.$kind.'.days'] = ['sometimes', 'integer', 'between:1,'.self::MAX_DAYS];
        }

        return $rules;
    }

    /**
     * Guarda lo que cambió. `owner` y `team`, ya como el ID interno: quien llama comprueba que son del negocio.
     *
     * @param  array<string, mixed>  $values
     */
    public static function save(Workspace $workspace, array $values): void
    {
        DB::transaction(function () use ($workspace, $values): void {
            $locked = Workspace::query()->lockForUpdate()->findOrFail($workspace->id); // otros módulos escriben en el mismo JSON
            $settings = (array) ($locked->settings ?? []);
            $saved = (array) ($settings['cases'] ?? []);
            foreach (array_intersect_key($values, self::defaults($locked)) as $key => $value) {
                // De los tipos y los pasos solo se guarda lo que mandan: el resto sigue lo de por defecto.
                $saved[$key] = in_array($key, ['kinds', 'steps'], true) ? self::merge((array) ($saved[$key] ?? []), (array) $value, $key === 'kinds') : $value;
            }
            $settings['cases'] = $saved;
            $locked->forceFill(['settings' => $settings])->save();
            $workspace->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array<string, mixed>
     */
    private static function merge(array $old, array $new, bool $deep): array
    {
        foreach ($new as $kind => $value) {
            $old[$kind] = $deep ? array_replace((array) ($old[$kind] ?? []), (array) $value) : array_values((array) $value);
        }

        return $old;
    }

    /** ¿Tiene una tienda conectada? */
    private static function sells(Workspace $workspace): bool
    {
        return DB::table('sites')->where('workspace_id', $workspace->id)->where('status', '!=', 'disconnected')->tap(SiteCapabilities::onlyShops(...))->exists();
    }
}
