<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Queries\AuditLogQuery;
use App\Support\Money\NumberStyle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Una entrada del registro de actividad en palabras (0.31.0, A8), igual para la pantalla y para el CSV: qué hizo
 * (`AuditActions::label`), de qué tipo, quién (`actor`: una persona del equipo, «Soporte de la agencia», «Soporte de la
 * plataforma» (0.44.0), «Soporte de la plataforma (nombre) como persona» (0.68.0), «La IA» o «Automático») y qué cambió, antes → después, con los valores ya enmascarados al guardarse (`RecordAuditLog`, Pii::mask).
 * Desde la 0.84.0 también qué se tocó (`subject`: `AuditSubjects`). Los IDs internos, los datos que no tienen nombre y los
 * valores internos sin texto (`CODES`) no se muestran. Todo se resuelve en lote: unas pocas consultas por página, nunca una
 * por fila.
 */
final class AuditEntryPresenter
{
    /** Cuántas filas de «qué cambió» se muestran por entrada (el resto, «y N más»). */
    public const MAX_CHANGES = 12;

    private const MAX_VALUE = 80;

    /** Los que son una frase escrita para leerse completa: qué cambió con una mejora de la agencia (0.94.0). */
    private const SENTENCES = ['improvement' => 240];

    private const MAX_LIST = 5;

    /**
     * Las acciones cuyo texto dice además el motivo guardado en ese campo (0.69.5): «Un lead de anuncios no se pudo
     * guardar: Meta no deja leer…».
     */
    private const REASON_IN_LABEL = ['lead_ads.lead_failed' => 'error'];

    /** Llaves que solo agrupan (`settings`, `config`): sus datos se muestran con su propio nombre. */
    private const CONTAINERS = ['settings', 'config'];

    /** Llaves de los registros que son internas: no son algo que la persona cambió. */
    private const HIDDEN = ['id', 'updated_at', 'created_at', 'deleted_at', 'request', 'refs', 'client', 'draft', 'proposal',
        'lesson', 'case', 'procedure', 'into', 'workspace', 'account', 'user', 'by', AuditSubjects::NAME];

    /**
     * Los campos que guardan un valor interno («calendar», «left») y no algo que alguien escribió: si ese valor no tiene su texto
     * en `audit.values`, no se muestra (0.84.0).
     */
    private const CODES = ['source', 'origin', 'via', 'kind', 'type', 'position', 'format', 'purpose', 'method', 'event', 'moment',
        'when', 'mode', 'platform', 'provider', 'status', 'scope', 'state', 'result', 'cycle', 'step', 'command', 'template', 'target', 'preset', 'action'];

    /** Los que dicen cómo se llama lo que se tocó: si ya se dice arriba, no se repiten abajo. */
    private const OWN_NAME = ['name', 'title', 'label'];

    /**
     * @param  Collection<int, AuditLog>  $logs
     * @return list<array<string, mixed>>
     */
    public static function rows(Collection $logs, string $workspaceId): array
    {
        $actors = self::actors($logs, $workspaceId);
        $impersonators = self::impersonators($logs);
        $subjects = AuditSubjects::of($logs, $workspaceId);

        return array_values($logs->map(fn (AuditLog $log) => self::row($log, $actors, $impersonators, $subjects[(int) $log->id] ?? null))->all());
    }

    /**
     * @param  array<string, array{kind: string, id: string|null, name: string}>  $actors
     * @param  array<string, string>  $impersonators
     * @param  array{name: string|null, path: string|null, kind: string}|null  $subject
     * @return array<string, mixed>
     */
    private static function row(AuditLog $log, array $actors, array $impersonators = [], ?array $subject = null): array
    {
        $changes = is_array($log->changes) ? $log->changes : null;
        $userId = $log->getAttribute('user_id');
        $actor = is_string($userId) && $userId !== ''
            ? ($actors[$userId] ?? ['kind' => 'user', 'id' => null, 'name' => self::text('audit.actors.deleted_user')])
            : self::machine($log->action, $changes);
        if ($log->action === 'support.entered' && $actor['kind'] === 'user') {
            $actor = self::supportActor('agency', $actor['id'], $actor['name']);
        } elseif (str_starts_with($log->action, 'support.platform_') && $actor['kind'] === 'user') {
            $actor = self::supportActor('platform', $actor['id'], $actor['name']);
        }
        // 0.68.0: lo hizo quien administra la plataforma desde la cuenta de esta persona («Entrar como esta persona»).
        $by = $log->getAttribute('impersonator_id');
        if (is_string($by) && $by !== '') {
            $actor = [
                'kind' => 'impersonation',
                'id' => $actor['id'],
                'name' => self::text('audit.actors.impersonation_named', [
                    'by' => $impersonators[$by] ?? self::text('audit.actors.deleted_user'),
                    'name' => $actor['name'],
                ]),
            ];
        }
        $group = AuditActions::groupOf($log->action);
        ['changes' => $diff, 'more' => $more, 'details' => $details] = self::describe($log->action, $subject !== null && $changes !== null ? array_diff_key($changes, array_flip(self::OWN_NAME)) : $changes);

        return [
            'id' => (int) $log->id,
            'action' => $log->action,
            'label' => self::label($log->action, $changes),
            'group' => $group,
            'group_label' => AuditActions::groupLabel($group),
            'actor' => $actor,
            'subject' => $subject,
            'changes' => $diff,
            'more_changes' => $more,
            'details' => $details,
            'created_at' => $log->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    /**
     * El texto de la acción y, en las de `REASON_IN_LABEL`, el motivo.
     *
     * @param  array<string, mixed>|null  $changes
     */
    public static function label(string $action, ?array $changes): string
    {
        $label = AuditActions::label($action);
        $field = self::REASON_IN_LABEL[$action] ?? null;
        $reason = $field !== null && is_string($changes[$field] ?? null) ? trim($changes[$field]) : '';

        return $reason !== '' ? $label.': '.$reason : $label;
    }

    /**
     * Sin persona: la IA si el registro lo dice (`origin`/`by`/`actor` = `ai`), la API si la acción es `…_by_api`, si
     * no, algo automático de la plataforma.
     *
     * @param  array<string, mixed>|null  $changes
     * @return array{kind: string, id: null, name: string}
     */
    public static function machine(string $action, ?array $changes): array
    {
        foreach (['origin', 'by', 'actor'] as $key) {
            if (($changes[$key] ?? null) === 'ai') {
                return ['kind' => 'ai', 'id' => null, 'name' => self::text('audit.actors.ai')];
            }
        }
        if (str_ends_with($action, '_by_api')) {
            return ['kind' => 'api', 'id' => null, 'name' => self::text('audit.actors.api')];
        }

        return ['kind' => 'system', 'id' => null, 'name' => self::text('audit.actors.system')];
    }

    /**
     * Quién es cada persona de la página: su nombre y si es de la agencia o de la plataforma (no es miembro del espacio de
     * trabajo y entró como soporte, o es de la agencia y le llevó algo desde su panel; `AuditLogQuery::supportKinds`).
     *
     * @param  Collection<int, AuditLog>  $logs
     * @return array<string, array{kind: string, id: string|null, name: string}>
     */
    private static function actors(Collection $logs, string $workspaceId): array
    {
        $ids = array_values($logs->pluck('user_id')->filter(fn ($id) => is_string($id) && $id !== '')->unique()->all());
        if ($ids === []) {
            return [];
        }
        $users = User::query()->whereIn('id', $ids)->get(['id', 'name'])->keyBy('id');
        $members = array_flip(DB::table('workspace_user')->where('workspace_id', $workspaceId)->whereIn('user_id', $ids)->pluck('user_id')->all());
        $support = AuditLogQuery::supportKinds($workspaceId, $ids);
        $out = [];
        foreach ($ids as $id) {
            $user = $users->get($id);
            if (! $user instanceof User) {
                $out[$id] = ['kind' => 'user', 'id' => null, 'name' => self::text('audit.actors.deleted_user')];

                continue;
            }
            $name = trim((string) $user->name) !== '' ? (string) $user->name : self::text('audit.actors.deleted_user');
            $out[$id] = ! isset($members[$id]) && isset($support[$id])
                ? self::supportActor($support[$id], $user->publicId(), $name)
                : ['kind' => 'user', 'id' => $user->publicId(), 'name' => $name];
        }

        return $out;
    }

    /**
     * Los nombres de quienes entraron como otra persona (0.68.0), en una consulta.
     *
     * @param  Collection<int, AuditLog>  $logs
     * @return array<string, string>
     */
    private static function impersonators(Collection $logs): array
    {
        $ids = array_values($logs->map(fn (AuditLog $log) => $log->getAttribute('impersonator_id'))
            ->filter(fn ($id) => is_string($id) && $id !== '')->unique()->all());
        if ($ids === []) {
            return [];
        }

        return User::query()->whereIn('id', $ids)->pluck('name', 'id')
            ->map(fn ($name) => trim((string) $name))->filter(fn (string $name) => $name !== '')->all();
    }

    /**
     * «Soporte de la agencia (nombre)» o «Soporte de la plataforma (nombre)».
     *
     * @return array{kind: string, id: string|null, name: string}
     */
    private static function supportActor(string $via, ?string $id, string $name): array
    {
        $kind = $via === 'platform' ? 'platform_support' : 'agency_support';

        return ['kind' => $kind, 'id' => $id, 'name' => self::text('audit.actors.'.$kind.'_named', ['name' => $name])];
    }

    /**
     * Qué cambió: `changes` antes → después (de `before`/`after`, de `from`/`to` o de un campo con su propio antes y
     * después) y `details` (lo demás que tiene nombre).
     *
     * @param  array<string, mixed>|null  $changes
     * @return array{changes: list<array{field: string, label: string, before: string, after: string}>, more: int, details: list<array{label: string, value: string}>}
     */
    public static function describe(string $action, ?array $changes): array
    {
        $rows = [];
        // Las entradas de antes de la 0.81.0 guardaron tapado el nombre del propio negocio: «Nombre: I****» no dice nada.
        if (in_array($action, ['workspace.created', 'platform.client_created'], true)) {
            unset($changes['name']);
        }
        if ($changes === null || $changes === []) {
            return ['changes' => [], 'more' => 0, 'details' => []];
        }
        foreach ([['before', 'after', false], ['from', 'to', true]] as [$b, $a, $both]) {
            $has = $both ? array_key_exists($b, $changes) && array_key_exists($a, $changes) : array_key_exists($b, $changes) || array_key_exists($a, $changes);
            if (! $has) {
                continue;
            }
            $before = $changes[$b] ?? null;
            $after = $changes[$a] ?? null;
            unset($changes[$b], $changes[$a]);
            if (self::isMap($before) || self::isMap($after)) {
                self::diff(self::asMap($before), self::asMap($after), '', '', $rows, 0);
            } elseif (self::blank($before) && self::blank($after)) {
                // «Valor: — → —» no dice nada (0.61.0): el registro de la bienvenida trae `before: []` sin `after`.
                continue;
            } elseif (! self::looksLikeId($before) || ! self::looksLikeId($after)) {
                $rows[] = self::changeRow($a, AuditActions::entry('change_of', $action) ?? self::text('audit.values.value'), $before, $after);
            }
        }
        foreach ($changes as $key => $value) {
            if (is_string($key) && is_array($value) && (self::pairOf($value, 'before', 'after') || self::pairOf($value, 'from', 'to'))) {
                [$old, $new] = array_key_exists('before', $value) ? [$value['before'], $value['after']] : [$value['from'], $value['to']];
                unset($changes[$key]);
                if (self::isMap($old) || self::isMap($new)) {
                    self::diff(self::asMap($old), self::asMap($new), $key, self::fieldLabel($key), $rows, 1);
                } else {
                    $rows[] = self::changeRow($key, self::fieldLabel($key), $old, $new);
                }
            }
        }
        $details = [];
        $money = self::money($action, $changes);
        foreach ($changes as $key => $value) {
            if (isset($money[$key])) {
                $details[] = $money[$key];

                continue;
            }
            if (! is_string($key) || self::hidden($key) || self::looksLikeId($value) || (is_array($value) && self::isMap($value)) || ($money !== [] && $key === 'currency')) {
                continue;
            }
            $label = self::text('audit.fields.'.$key, [], '');
            $value = $key === 'fields' ? self::fieldNames($value) : $value;
            if ($label === '' || self::blank($value) || self::internal($value, $key)) {
                continue;
            }
            $details[] = ['label' => $label, 'value' => self::value($value, $key)];
        }

        return ['changes' => array_slice($rows, 0, self::MAX_CHANGES), 'more' => max(0, count($rows) - self::MAX_CHANGES), 'details' => $details];
    }

    /**
     * El dinero que esa acción dice con su nombre y en la moneda del registro (0.85.0, `audit.money_of`): «Devuelto: $60.000».
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, array{label: string, value: string}>
     */
    private static function money(string $action, array $changes): array
    {
        $currency = $changes['currency'] ?? null;
        $out = [];
        foreach (is_string($currency) && $currency !== '' ? $changes : [] as $key => $value) {
            $label = is_numeric($value) ? AuditActions::entry('money_of', $action.'.'.$key) : null;
            if ($label !== null) {
                $out[$key] = ['label' => $label, 'value' => OrderActions::money((string) $value, $currency)];
            }
        }

        return $out;
    }

    /**
     * Una línea para el CSV: «Moneda: COP → MXN; Rol: Agente → Administrador».
     *
     * @param  array{changes?: list<array{label: string, before: string, after: string}>, more_changes?: int}  $row
     */
    public static function changesLine(array $row): string
    {
        $parts = array_map(fn (array $c) => $c['label'].': '.$c['before'].' → '.$c['after'], $row['changes'] ?? []);
        if (($row['more_changes'] ?? 0) > 0) {
            $parts[] = self::text('audit.values.more', ['count' => $row['more_changes']]);
        }

        return implode('; ', $parts);
    }

    /**
     * Qué hizo y a qué, para el CSV: «Publicó una automatización: Carrito abandonado».
     *
     * @param  array<string, mixed>  $row
     */
    public static function labelLine(array $row): string
    {
        $name = is_array($row['subject'] ?? null) ? ($row['subject']['name'] ?? null) : null;

        return (string) $row['label'].(is_string($name) ? ': '.$name : '');
    }

    /** @param  array{details?: list<array{label: string, value: string}>}  $row */
    public static function detailsLine(array $row): string
    {
        return implode('; ', array_map(fn (array $d) => $d['label'].': '.$d['value'], $row['details'] ?? []));
    }

    /**
     * Las diferencias entre dos mapas, un nivel hacia adentro («Horario › Inicio»); más adentro, «N datos».
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @param  list<array{field: string, label: string, before: string, after: string}>  $rows
     */
    private static function diff(array $before, array $after, string $path, string $prefix, array &$rows, int $depth): void
    {
        $keys = array_values(array_unique([...array_keys($after), ...array_keys($before)]));
        foreach ($keys as $key) {
            $key = (string) $key;
            if (self::hidden($key)) {
                continue;
            }
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if (self::same($old, $new)) {
                continue;
            }
            $field = $path === '' ? $key : $path.'.'.$key;
            if ($depth === 0 && in_array($key, self::CONTAINERS, true) && (self::isMap($old) || self::isMap($new))) {
                self::diff(self::asMap($old), self::asMap($new), $field, $prefix, $rows, $depth);

                continue;
            }
            $label = $prefix === '' ? self::fieldLabel($key) : $prefix.' › '.self::fieldLabel($key);
            if ($depth < 1 && (self::isMap($old) || self::isMap($new))) {
                self::diff(self::asMap($old), self::asMap($new), $field, $label, $rows, $depth + 1);

                continue;
            }
            $rows[] = self::changeRow($field, $label, $old, $new);
        }
    }

    /** @return array{field: string, label: string, before: string, after: string} */
    private static function changeRow(string $field, string $label, mixed $before, mixed $after): array
    {
        $key = (string) last(explode('.', $field));

        return ['field' => $field, 'label' => $label, 'before' => self::value($before, $key), 'after' => self::value($after, $key)];
    }

    /**
     * Un valor en palabras: Sí/No, «—», el nombre de un estado o rol conocido, una lista corta o «N datos». Con el campo
     * (`$field`), los valores propios de ese campo (`audit.values.fields.<campo>.<valor>`: la actividad «health» es
     * «Salud y bienestar»; la industria «unchanged», «Sin cambios»), para que nunca salga una clave técnica (0.59.0).
     */
    public static function value(mixed $value, ?string $field = null): string
    {
        if ($field !== null && is_string($value) && preg_match('/^[a-z_]+$/', $value) === 1) {
            $own = self::text('audit.values.fields.'.$field.'.'.$value, [], '');
            if ($own === '' && $field === 'vertical') {
                $own = self::text('onboarding.verticals.'.$value.'.name', [], '');
            }
            if ($own !== '') {
                return $own;
            }
        }
        if ($value === null || $value === '' || $value === []) {
            return self::text('audit.values.empty');
        }
        if (is_bool($value)) {
            return self::text($value ? 'audit.values.true' : 'audit.values.false');
        }
        if (is_int($value) || is_float($value)) {
            return self::number($value);
        }
        if (is_string($value)) {
            if ($field === 'timezone' && str_contains($value, '/')) {
                return str_replace('_', ' ', substr($value, (int) strrpos($value, '/') + 1)); // «America/Mexico_City» → «Mexico City»
            }
            $known = self::text('audit.values.common.'.$value, [], '');
            if ($known !== '' && preg_match('/^[a-z_]+$/', $value) === 1) {
                return $known;
            }

            $max = self::SENTENCES[$field ?? ''] ?? self::MAX_VALUE;

            return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1).'…' : $value;
        }
        if (is_array($value) && array_is_list($value) && array_filter($value, fn ($v) => ! is_scalar($v) && $v !== null) === []) {
            $items = array_map(fn ($v) => self::value($v), array_slice($value, 0, self::MAX_LIST));
            $line = implode(', ', $items);
            if (count($value) > self::MAX_LIST) {
                $line .= ' '.self::text('audit.values.more', ['count' => count($value) - self::MAX_LIST]);
            }

            return $line;
        }

        return self::text('audit.values.many', ['count' => is_countable($value) ? count($value) : 1]);
    }

    /** Un precio o una cantidad grande con sus miles («80.000»); un año o un conteo, tal cual. */
    private static function number(int|float $value): string
    {
        $decimals = is_float($value) && floor($value) !== $value ? 2 : 0;

        return abs($value) >= 10000 || $decimals > 0 ? NumberStyle::format((float) $value, $decimals) : (string) $value;
    }

    /**
     * «Campos: Nombre, Ciudad»: la lista de lo que se cambió (`fields`), en palabras. Los que no tienen nombre no se listan.
     *
     * @return list<string>
     */
    private static function fieldNames(mixed $fields): array
    {
        $names = [];
        foreach (is_array($fields) ? $fields : [] as $field) {
            $name = is_string($field) ? self::text('audit.field_names.'.$field, [], self::text('audit.fields.'.$field, [], '')) : '';
            if ($name !== '') {
                $names[$name] = $name;
            }
        }

        return array_values($names);
    }

    /** ¿Es un valor interno sin texto propio? («amor_amistad_co»). Lo que escribió una persona nunca lo es. */
    private static function internal(mixed $value, string $field): bool
    {
        if (! is_string($value) || preg_match('/^[a-z0-9]+([_.-][a-z0-9]+)*$/', $value) !== 1) {
            return false;
        }

        return (in_array($field, self::CODES, true) || str_contains($value, '_')) && self::value($value, $field) === $value;
    }

    private static function fieldLabel(string $key): string
    {
        $label = self::text('audit.fields.'.$key, [], '');

        return $label !== '' ? $label : ucfirst(str_replace(['_', '-'], ' ', $key));
    }

    private static function hidden(string $key): bool
    {
        return in_array($key, self::HIDDEN, true) || str_ends_with($key, '_id') || str_ends_with($key, '_ids') || str_starts_with($key, '_');
    }

    /** Un ID interno o público (`usr_01J…`, un ULID, un número de fila): no se muestra. */
    private static function looksLikeId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([a-z]{2,4}_)?[0-9A-HJKMNP-TV-Z]{26}$/', $value) === 1;
    }

    private static function blank(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    private static function isMap(mixed $value): bool
    {
        return is_array($value) && $value !== [] && ! array_is_list($value);
    }

    /** @return array<array-key, mixed> */
    private static function asMap(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @param array<array-key, mixed> $value */
    private static function pairOf(array $value, string $a, string $b): bool
    {
        return count($value) === 2 && array_key_exists($a, $value) && array_key_exists($b, $value);
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if (($a === null || $a === '' || $a === []) && ($b === null || $b === '' || $b === [])) {
            return true;
        }

        return is_array($a) && is_array($b) ? json_encode($a) === json_encode($b) : $a === $b;
    }

    /** @param array<string, mixed> $replace */
    private static function text(string $key, array $replace = [], ?string $missing = null): string
    {
        $text = __($key, $replace);
        if (! is_string($text) || ($missing !== null && $text === $key)) {
            return $missing ?? $key;
        }

        return $text;
    }
}
