<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Queries;

use App\Domain\Contacts\Models\ContactField;
use App\Domain\Segments\Compiler\CompileContext;
use App\Domain\Segments\Compiler\SegmentCompiler;
use App\Domain\Segments\Definition\DefinitionValidator;
use App\Domain\Segments\Definition\InvalidDefinition;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Query\Builder;

/**
 * Los filtros de Personas como condiciones de un grupo (0.32.0, K13): **la** traducción que usan los filtros nuevos de la
 * lista («¿Quién es?», un campo propio y «escribió en los últimos N días», que se aplican con el motor de segmentos) y
 * «Guardar como grupo» (todos los filtros menos la búsqueda por texto), así lo que se ve es lo que queda en el grupo.
 */
final class ContactListSegment
{
    /** Los filtros de la lista que se aplican con el motor de segmentos. */
    public const SEGMENT_FILTERS = ['relationship', 'field', 'wrote_days'];

    /** Los que no pasan a un grupo: la búsqueda por texto (por nombre, correo o teléfono) y el orden. */
    public const NOT_SAVED = ['q', 'sort'];

    /**
     * Las condiciones de los filtros (todos, o solo los de `$only`), en el orden de la lista.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $only
     * @return list<array<string, mixed>>
     */
    public static function conditions(array $filters, ?array $only = null): array
    {
        $text = fn (string $key): ?string => ($only === null || in_array($key, $only, true)) && is_scalar($filters[$key] ?? null) && trim((string) $filters[$key]) !== ''
            ? trim((string) $filters[$key]) : null;
        $out = [];
        if (($v = $text('stage')) !== null) {
            $out[] = ['type' => 'attribute', 'field' => 'lifecycle_stage', 'operator' => 'eq', 'value' => $v];
        }
        if (($v = $text('city')) !== null) {
            $out[] = ['type' => 'attribute', 'field' => 'city', 'operator' => 'eq', 'value' => $v];
        }
        if (($v = $text('rfm_segment')) !== null) {
            $out[] = ['type' => 'prediction', 'field' => 'rfm_segment', 'operator' => 'eq', 'value' => $v];
        }
        if (($v = $text('tag')) !== null) {
            $out[] = ['type' => 'attribute', 'field' => 'tags', 'operator' => 'contains_any', 'value' => [$v]];
        }
        if (($v = $text('reach')) !== null) {
            $out[] = ['type' => 'attribute', 'field' => 'reach', 'operator' => 'eq', 'value' => $v];
        }
        if (in_array($v = $text('buyers'), ['1', '0'], true)) {
            $out[] = ['type' => 'purchase', 'field' => 'orders_count', 'operator' => $v === '1' ? 'gt' : 'eq', 'value' => 0];
        }
        if (($v = $text('consent')) !== null) {
            $out[] = ['type' => 'consent', 'channel' => $v, 'purpose' => 'marketing', 'status' => 'granted'];
        }
        if (($v = $text('segment')) !== null) {
            $out[] = ['type' => 'segment', 'segment_id' => $v, 'operator' => 'in'];
        }
        if (($v = $text('temperature')) !== null) {
            $out[] = ['type' => 'lead', 'field' => 'open_temperature', 'operator' => 'eq', 'value' => $v];
        }
        if (($v = $text('relationship')) !== null) {
            $out[] = ['type' => 'attribute', 'field' => 'relationship', 'operator' => 'eq', 'value' => $v];
        }
        if (($v = $text('field')) !== null) {
            $out[] = self::field($v, $only === null || in_array('field', $only, true) ? ($filters['field_value'] ?? null) : null);
        }
        if (($v = $text('wrote_days')) !== null) {
            $out[] = ['type' => 'chat', 'field' => 'wrote', 'channel' => 'any', 'operator' => 'ever', 'window' => ['kind' => 'last_days', 'days' => (int) $v]];
        }

        return $out;
    }

    /**
     * El grupo de los filtros (sin la búsqueda por texto), o null si no queda ninguno.
     *
     * @param  array<string, mixed>  $filters
     * @return array{op: string, conditions: list<array<string, mixed>>}|null
     */
    public static function definition(array $filters): ?array
    {
        $conditions = self::conditions(array_diff_key($filters, array_flip(self::NOT_SAVED)));

        return $conditions === [] ? null : ['op' => 'and', 'conditions' => $conditions];
    }

    /**
     * Los IDs internos de los contactos que cumplen los filtros nuevos (una subconsulta para `whereIn`), null sin esos
     * filtros. Un filtro que ya no vale (un campo borrado o marcado como sensible) deja la lista vacía.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function ids(Workspace $workspace, array $filters): Builder|false|null
    {
        $conditions = self::conditions($filters, self::SEGMENT_FILTERS);
        if ($conditions === []) {
            return null;
        }
        try {
            $ast = app(DefinitionValidator::class)->validate(['op' => 'and', 'conditions' => $conditions]);
        } catch (InvalidDefinition) {
            return false;
        }

        return app(SegmentCompiler::class)->query($ast, new CompileContext($workspace))->select('c.id');
    }

    /**
     * Un campo propio: sin valor, «tiene el dato»; con valor, según su tipo (una opción o un número, igual; un texto, que
     * lo contenga; sí/no con `1`/`0`; una fecha, ese día).
     *
     * @return array<string, mixed>
     */
    private static function field(string $key, mixed $value): array
    {
        $base = ['type' => 'attribute', 'field' => 'custom.'.$key];
        $value = is_scalar($value) ? trim((string) $value) : '';
        if ($value === '') {
            return $base + ['operator' => 'is_set'];
        }
        $type = (string) (ContactField::query()->where('key', $key)->value('type') ?? 'text');

        return $base + match ($type) {
            'bool' => ['operator' => in_array($value, ['1', 'true', 'si', 'sí'], true) ? 'is_true' : 'is_false'],
            'number' => ['operator' => 'eq', 'value' => $value],
            'enum' => ['operator' => 'eq', 'value' => $value],
            'date' => ['operator' => 'between', 'value' => [$value, $value]],
            default => ['operator' => 'contains', 'value' => $value],
        };
    }
}
