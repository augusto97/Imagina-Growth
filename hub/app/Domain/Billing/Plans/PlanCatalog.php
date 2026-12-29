<?php

declare(strict_types=1);

namespace App\Domain\Billing\Plans;

use App\Domain\Billing\Models\Plan;
use Illuminate\Support\Facades\Schema;

/** Los planes de `config/igr-plans.php` en la tabla `plans` (idempotente). */
final class PlanCatalog
{
    /** Plan de una cuenta sin plan cuando la configuración no dice otro (S3). */
    public const DEFAULT_PLAN = 'diagnostico';

    /** Valor de `igr-plans.default_plan` que deja «sin plan = todo permitido» (solo desarrollo y pruebas). */
    public const UNRESTRICTED = 'none';

    /** Las columnas que llegaron con la 0.72.0. */
    private const PRICING_COLUMNS = ['included_contacts', 'clients_included', 'extra_client_usd', 'extra_client_cop', 'ai_by_consumption'];

    /** @return list<string> */
    public static function modules(): array
    {
        return array_values(array_map('strval', (array) config('igr-plans.modules', [])));
    }

    /** Clave del plan por defecto (`igr-plans.default_plan`), o null si está en `none`. */
    public static function defaultPlanId(): ?string
    {
        $id = trim((string) config('igr-plans.default_plan', self::DEFAULT_PLAN));
        if ($id === self::UNRESTRICTED) {
            return null;
        }

        return $id !== '' ? $id : self::DEFAULT_PLAN;
    }

    /**
     * El que rige en una cuenta sin plan, si no cuesta nada (0.98.0): no es un plan que se ofrezca ni se elija, y donde se nombra dice
     * «Sin plan». Null si por defecto rige uno de pago o ninguno.
     */
    public static function noPlanId(): ?string
    {
        $id = self::defaultPlanId();
        $plan = $id === null ? null : self::findOrDefinition($id);

        return $plan !== null && (float) $plan->price_usd <= 0 && (float) $plan->price_cop <= 0 ? $id : null;
    }

    public static function platformPlanId(): string
    {
        $id = trim((string) config('igr-plans.platform_plan', 'plataforma'));

        return $id !== '' ? $id : 'plataforma';
    }

    /**
     * El plan guardado o, si falta en la tabla, el de la configuración sin guardar. Si tampoco está en la
     * configuración, el mínimo absoluto: ningún módulo, sin correo de la plataforma y sin IA.
     */
    public static function findOrDefinition(string $id): Plan
    {
        $plan = Plan::query()->find($id);
        if ($plan !== null) {
            return $plan;
        }
        $def = config("igr-plans.plans.{$id}");
        $plan = new Plan;
        $plan->forceFill(['id' => $id] + (is_array($def) ? self::attributes($def) : [
            'name' => 'Sin plan', 'metric' => 'orders', 'included' => 0, 'modules' => [],
            'limits' => ['emails' => 0, 'ai_budget_usd' => 0], 'price_usd' => '0', 'price_cop' => null, 'public' => false,
        ]));

        return $plan;
    }

    /** Crea el plan desde la configuración si falta en la tabla (no pisa uno editado). */
    public static function ensure(string $id): bool
    {
        if (Plan::query()->whereKey($id)->exists()) {
            return true;
        }
        $def = config("igr-plans.plans.{$id}");
        if (! is_array($def)) {
            return false;
        }
        Plan::query()->create(['id' => $id] + self::stored($def, true));

        return true;
    }

    /**
     * Las columnas de la 0.72.0 (medida doble, precio de agencia e IA por consumo) de un plan de la configuración.
     *
     * @return array<string, mixed>
     */
    public static function pricingColumns(string $id): array
    {
        return array_intersect_key(self::attributes((array) config("igr-plans.plans.{$id}", [])), array_flip(self::PRICING_COLUMNS));
    }

    /**
     * Carga los planes de config/igr-plans.php. Con $overwrite = false solo crea los que faltan: los planes se
     * editan en el panel de la plataforma y la configuración no debe pisar esos cambios.
     *
     * @return int planes sincronizados
     */
    public function sync(bool $overwrite = true): int
    {
        $count = 0;
        foreach ((array) config('igr-plans.plans', []) as $id => $def) {
            $plan = Plan::query()->find((string) $id);
            if ($plan !== null && ! $overwrite) {
                continue;
            }
            // Archivar o restaurar es del panel: la configuración solo dice cómo nace el plan.
            $plan === null
                ? Plan::query()->create(['id' => (string) $id] + self::stored((array) $def, true))
                : $plan->fill(self::stored((array) $def, false))->save();
            $count++;
        }

        return $count;
    }

    /**
     * Lo que se guarda. Las migraciones anteriores a la 0.72.0 también cargan los planes: ahí todavía no están las
     * columnas nuevas y se dejan por fuera (las completa `2027_08_16_720100`).
     *
     * @param  array<mixed>  $def
     * @return array<string, mixed>
     */
    private static function stored(array $def, bool $new): array
    {
        $attributes = self::attributes($def);
        if (! Schema::hasColumn('plans', 'ai_by_consumption')) {
            $attributes = array_diff_key($attributes, array_flip(self::PRICING_COLUMNS));
        }
        // Lo mismo antes de la 0.98.0: la completa `2027_11_28_980001`.
        if (! Schema::hasColumn('plans', 'plus_tax')) {
            unset($attributes['plus_tax']);
        }

        return $attributes + ($new && (bool) ($def['archived'] ?? false) ? ['archived_at' => now()] : []);
    }

    /**
     * @param  array<mixed>  $def
     * @return array<string, mixed>
     */
    private static function attributes(array $def): array
    {
        return [
            'name' => (string) ($def['name'] ?? ''),
            'metric' => in_array($def['metric'] ?? null, Plan::METRICS, true) ? (string) $def['metric'] : Plan::ORDERS,
            'included' => (int) ($def['included'] ?? 0),
            'included_contacts' => isset($def['included_contacts']) ? (int) $def['included_contacts'] : null,
            'modules' => array_values(array_intersect((array) ($def['modules'] ?? []), self::modules())),
            'limits' => (array) ($def['limits'] ?? []),
            'price_usd' => (string) ($def['price_usd'] ?? 0),
            'price_cop' => isset($def['price_cop']) ? (string) $def['price_cop'] : null,
            'clients_included' => isset($def['clients_included']) ? (int) $def['clients_included'] : null,
            'extra_client_usd' => isset($def['extra_client_usd']) ? (string) $def['extra_client_usd'] : null,
            'extra_client_cop' => isset($def['extra_client_cop']) ? (string) $def['extra_client_cop'] : null,
            'ai_by_consumption' => (bool) ($def['ai_by_consumption'] ?? false),
            // Los que se pagan muestran «+ IVA» (0.98.0), salvo que el suyo diga otra cosa.
            'plus_tax' => (bool) ($def['plus_tax'] ?? (float) ($def['price_usd'] ?? 0) > 0),
            'public' => (bool) ($def['public'] ?? true),
        ];
    }
}
