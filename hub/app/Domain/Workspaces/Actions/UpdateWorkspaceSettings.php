<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Commerce\Support\CurrencyChange;
use App\Domain\Workspaces\Events\WorkspaceCurrencyChanged;
use App\Domain\Workspaces\Events\WorkspaceHoursChanged;
use App\Domain\Workspaces\Events\WorkspaceVerticalChanged;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;

final class UpdateWorkspaceSettings
{
    public function __construct(private RecordAuditLog $audit, private CurrencyChange $currency) {}

    /**
     * @param  array<string, mixed>  $attributes  campos ya validados
     */
    public function handle(Workspace $workspace, array $attributes): Workspace
    {
        $hoursBefore = BusinessHours::of($workspace);
        $currency = strtoupper((string) ($attributes['currency'] ?? $workspace->currency));
        if ($currency !== strtoupper((string) $workspace->currency)) {
            // El cambio y su marca se guardan juntos (0.76.0): si el recálculo no alcanza a encolarse, la noche lo retoma.
            $attributes['settings'] = [CurrencyChange::SETTING => $this->currency->start($workspace, $currency)] + (array) ($attributes['settings'] ?? $workspace->settings ?? []);
        }
        $workspace->fill($attributes);
        $changes = $workspace->getDirty();
        if ($changes !== []) {
            // Antes y después de lo que cambió, para el registro de actividad legible (0.31.0, A8).
            [$before, $after] = self::onlyChanged(self::readable(array_intersect_key($workspace->getRawOriginal(), $changes)), self::readable($changes));
            // El avance del cambio de moneda no es un ajuste que alguien eligió: basta con «Moneda».
            unset($before['settings'][CurrencyChange::SETTING], $after['settings'][CurrencyChange::SETTING]);
            [$before, $after] = [array_filter($before, fn ($v) => $v !== []), array_filter($after, fn ($v) => $v !== [])];
            // El nombre del negocio no es un dato personal: con la llave `name` la auditoría lo enmascararía.
            [$before, $after] = [self::businessName($before), self::businessName($after)];
            $workspace->save();
            $this->audit->handle('workspace.updated', $workspace, ['before' => $before, 'after' => $after], $workspace->id, $workspace->account_id);
            if (array_key_exists('currency', $changes)) {
                WorkspaceCurrencyChanged::dispatch($workspace);
            }
            if (array_key_exists('vertical', $changes)) {
                WorkspaceVerticalChanged::dispatch($workspace, is_string($changes['vertical']) ? $changes['vertical'] : null);
            }
            // El horario de llamadas de WhatsApp sale de aquí (0.35.0): si cambió, se vuelve a mandar a Meta.
            if (array_key_exists('timezone', $changes) || array_key_exists('country', $changes) || BusinessHours::of($workspace) !== $hoursBefore) {
                WorkspaceHoursChanged::dispatch($workspace);
            }
        }

        return $workspace;
    }

    /**
     * Los ajustes guardados como JSON se registran como datos, no como texto.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function readable(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($value) && ($value[0] ?? '') === '{') {
                $decoded = json_decode($value, true);
                $values[$key] = is_array($decoded) ? $decoded : $value;
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function businessName(array $values): array
    {
        if (array_key_exists('name', $values)) {
            $values = ['business_name' => $values['name']] + $values;
            unset($values['name']);
        }

        return $values;
    }

    /**
     * De los ajustes (JSON) solo las llaves que cambiaron, no el JSON completo dos veces.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function onlyChanged(array $before, array $after): array
    {
        foreach ($after as $key => $value) {
            $old = $before[$key] ?? null;
            if (is_array($value) && is_array($old)) {
                $keys = array_filter(array_unique([...array_keys($old), ...array_keys($value)]), fn ($k) => ($old[$k] ?? null) !== ($value[$k] ?? null));
                $before[$key] = array_intersect_key($old, array_flip($keys));
                $after[$key] = array_intersect_key($value, array_flip($keys));
            }
        }

        return [$before, $after];
    }
}
