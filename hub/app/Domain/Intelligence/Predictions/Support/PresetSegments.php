<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Predictions\Support;

use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Los grupos de «Úsalas con un clic» en Predicciones: sus condiciones, si ya hay predicciones para armarlos y si el negocio
 * ya tiene uno igual (0.78.0: antes se creaba vacío sin predicciones y repetido en cada clic).
 */
final class PresetSegments
{
    public const KEYS = ['high_value_at_risk', 'buying_soon', 'disengaged'];

    /** Los dos datos con los que se mide el «alto valor». */
    private const VALUE_FIELDS = ['predicted_clv_12m', 'total_spent'];

    /**
     * @return array{name: string, description: string, definition: array{op: string, conditions: list<array<string, mixed>>}}
     */
    public static function definition(Workspace $workspace, string $key): array
    {
        [$name, $description, $conditions] = match ($key) {
            'high_value_at_risk' => [__('Alto valor y en riesgo'), self::hasClv($workspace->id)
                ? __('El 25 % que más esperamos que te compre, con riesgo medio o alto de irse.')
                : __('El 25 % que más te ha comprado, con riesgo medio o alto de irse.'), [
                    ['type' => 'prediction', 'field' => 'churn_band', 'operator' => 'in', 'value' => ['medium', 'high']],
                    self::highValue($workspace->id),
                ]],
            'buying_soon' => [__('Compran pronto'), __('Su próxima compra esperada cae en los próximos 14 días.'), [
                ['type' => 'prediction', 'field' => 'expected_next_order_at', 'operator' => 'within_next_days', 'value' => 14],
            ]],
            default => [__('Sin interacción'), __('Casi no abren ni responden: buenos candidatos para sacar de los envíos masivos.'), [
                ['type' => 'prediction', 'field' => 'engagement_score', 'operator' => 'lt', 'value' => 10],
            ]],
        };

        return ['name' => $name, 'description' => $description, 'definition' => ['op' => 'and', 'conditions' => $conditions]];
    }

    /** ¿Ya hay predicciones para este grupo? Sin ellas nacería vacío. */
    public static function ready(Workspace $workspace, string $key): bool
    {
        $contacts = DB::table('contacts')->where('workspace_id', $workspace->id)->whereNull('deleted_at')->whereNull('merged_into_id');

        return match ($key) {
            'high_value_at_risk' => $contacts->whereNotNull('churn_band')->where(fn ($q) => $q->where('predicted_clv_12m_ws', '>', 0)->orWhere('revenue_total_ws', '>', 0))->exists(),
            'buying_soon' => $contacts->whereNotNull('expected_next_order_at')->exists(),
            default => $contacts->whereNotNull('engagement_score')->exists(),
        };
    }

    /**
     * El grupo que el negocio ya tiene con las mismas condiciones, aunque le haya cambiado el nombre. El valor (a futuro o lo
     * que ya compró) no se compara: es el del día en que se creó.
     */
    public static function existing(Workspace $workspace, string $key): ?Segment
    {
        $wanted = self::signature(self::definition($workspace, $key)['definition']);

        return Segment::query()->where('workspace_id', $workspace->id)->where('kind', Segment::KIND_DYNAMIC)->where('definition', 'like', '%prediction%')
            ->orderByDesc('id')->get()->first(fn (Segment $s): bool => self::signature((array) $s->definition) === $wanted);
    }

    /** @param array<string, mixed> $definition */
    private static function signature(array $definition): string
    {
        $parts = [];
        foreach ((array) ($definition['conditions'] ?? []) as $c) {
            $field = is_array($c) ? (string) ($c['field'] ?? '') : '';
            $parts[] = in_array($field, self::VALUE_FIELDS, true)
                ? ['value', $c['operator'] ?? null]
                : [$c['type'] ?? null, $field, $c['operator'] ?? null, $c['value'] ?? null, $c['conditions'] ?? null];
        }
        sort($parts);

        return ($definition['op'] ?? '').json_encode($parts);
    }

    /**
     * «Alto valor» es el 25 % que más esperamos que compre o, mientras no se calcula, el que más ha comprado (0.84.0: sin el
     * servicio de predicciones completo este grupo nunca se podía crear).
     *
     * @return array<string, mixed>
     */
    private static function highValue(string $workspaceId): array
    {
        return self::hasClv($workspaceId)
            ? ['type' => 'prediction', 'field' => 'predicted_clv_12m', 'operator' => 'gte', 'value' => self::p75($workspaceId, 'predicted_clv_12m_ws')]
            : ['type' => 'purchase', 'field' => 'total_spent', 'operator' => 'gte', 'value' => self::p75($workspaceId, 'revenue_total_ws')];
    }

    private static function hasClv(string $workspaceId): bool
    {
        return DB::table('contacts')->where('workspace_id', $workspaceId)->where('predicted_clv_12m_ws', '>', 0)->exists();
    }

    private static function p75(string $workspaceId, string $column): float
    {
        $values = fn () => DB::table('contacts')->where('workspace_id', $workspaceId)->whereNull('deleted_at')->whereNull('merged_into_id')->where($column, '>', 0);
        $total = $values()->count();

        return $total === 0 ? 0.0 : round((float) $values()->orderBy($column)->offset((int) floor($total * 0.75))->limit(1)->value($column), 2);
    }
}
