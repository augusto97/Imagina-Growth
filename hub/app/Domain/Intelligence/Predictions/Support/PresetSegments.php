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

    /**
     * @return array{name: string, description: string, definition: array{op: string, conditions: list<array<string, mixed>>}}
     */
    public static function definition(Workspace $workspace, string $key): array
    {
        [$name, $description, $conditions] = match ($key) {
            'high_value_at_risk' => [__('Alto valor y en riesgo'), __('CLV previsto en el 25% más alto y riesgo de abandono medio o alto.'), [
                ['type' => 'prediction', 'field' => 'churn_band', 'operator' => 'in', 'value' => ['medium', 'high']],
                ['type' => 'prediction', 'field' => 'predicted_clv_12m', 'operator' => 'gte', 'value' => self::p75Clv($workspace->id)],
            ]],
            'buying_soon' => [__('Compran pronto'), __('Su próxima compra esperada cae en los próximos 14 días.'), [
                ['type' => 'prediction', 'field' => 'expected_next_order_at', 'operator' => 'within_next_days', 'value' => 14],
            ]],
            default => [__('Sin interacción'), __('Puntaje de interacción menor que 10: buenos candidatos para suprimir de los envíos.'), [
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
            'high_value_at_risk' => $contacts->whereNotNull('churn_band')->where('predicted_clv_12m_ws', '>', 0)->exists(),
            'buying_soon' => $contacts->whereNotNull('expected_next_order_at')->exists(),
            default => $contacts->whereNotNull('engagement_score')->exists(),
        };
    }

    /**
     * El grupo que el negocio ya tiene con las mismas condiciones, aunque le haya cambiado el nombre. El valor a futuro no se
     * compara: es el del día en que se creó.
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
            $parts[] = [$c['type'] ?? null, $field, $c['operator'] ?? null, $field === 'predicted_clv_12m' ? null : ($c['value'] ?? null), $c['conditions'] ?? null];
        }
        sort($parts);

        return ($definition['op'] ?? '').json_encode($parts);
    }

    private static function p75Clv(string $workspaceId): float
    {
        $values = DB::table('contacts')->where('workspace_id', $workspaceId)->whereNotNull('predicted_clv_12m_ws')
            ->where('predicted_clv_12m_ws', '>', 0)->orderBy('predicted_clv_12m_ws')->pluck('predicted_clv_12m_ws')->map(fn ($v) => (float) $v)->all();

        return $values === [] ? 0.0 : round($values[(int) floor(count($values) * 0.75)], 2);
    }
}
