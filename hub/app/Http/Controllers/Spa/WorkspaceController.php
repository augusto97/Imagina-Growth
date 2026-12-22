<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Commerce\Support\CurrencyChange;
use App\Domain\Onboarding\Support\Verticals;
use App\Domain\Workspaces\Actions\CreateWorkspace;
use App\Domain\Workspaces\Actions\UpdateWorkspaceSettings;
use App\Domain\Workspaces\Data\WorkspaceData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Http\Controllers\Spa\Concerns\Presenters;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class WorkspaceController
{
    /** POST /api/workspaces */
    public function store(Request $request, CreateWorkspace $create): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = WorkspaceData::validateAndCreate($request->except('account_id'));
        $account = $request->filled('account_id') ? Account::findByPublicId((string) $request->input('account_id')) : null;
        if ($request->filled('account_id') && $account === null) {
            return response()->json(['message' => __('La cuenta no existe.')], 422);
        }
        $workspace = $create->handle($user, $data, $account);

        return response()->json(Presenters::workspace($workspace, WorkspaceRole::Owner), 201);
    }

    /** GET /api/w/{workspace} */
    public function show(CurrentWorkspace $current): JsonResponse
    {
        return response()->json(Presenters::workspace($current->get(), $current->role()));
    }

    /** PATCH /api/w/{workspace} */
    public function update(Request $request, CurrentWorkspace $current, UpdateWorkspaceSettings $update): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'country' => ['sometimes', 'string', 'size:2'],
            'timezone' => ['sometimes', 'timezone'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'locale' => ['sometimes', 'in:es-CO,es-MX,es-VE'],
            'industry' => ['sometimes', 'nullable', 'string', 'max:40'],
            // A qué se dedica (rediseño v2 §11.1): lo elige el asistente y se cambia aquí, en Configuración.
            'vertical' => ['sometimes', 'nullable', Rule::in(Verticals::keys())],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'privacy_policy_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            // El único horario de atención (Tu negocio, 0.34.0, A11): un horario por día («HH:MM-HH:MM» o null = cerrado) y
            // «cerrado en festivos». Lo de antes (`days`, `start`, `end`: una franja para todos los días) se sigue aceptando.
            'business_hours' => ['sometimes', 'nullable', 'array'],
            ...array_combine(
                array_map(fn (string $d) => 'business_hours.'.$d, BusinessHours::DAYS),
                array_fill(0, 7, ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/']),
            ),
            'business_hours.closed_holidays' => ['sometimes', 'boolean'],
            'business_hours.days' => ['sometimes', 'array', 'min:1', 'max:7'],
            'business_hours.days.*' => ['integer', 'between:1,7'],
            'business_hours.start' => ['required_with:business_hours.days', 'date_format:H:i'],
            'business_hours.end' => ['required_with:business_hours.days', 'date_format:H:i', 'after:business_hours.start'],
        ], [
            'business_hours.days.min' => __('Elige al menos un día de atención.'),
            'business_hours.end.after' => __('La hora de cierre debe ser después de la de apertura.'),
            ...array_combine(
                array_map(fn (string $d) => 'business_hours.'.$d.'.regex', BusinessHours::DAYS),
                array_fill(0, 7, __('Escribe la hora en que abre y la hora en que cierra.')),
            ),
        ]);
        if (is_array($data['business_hours'] ?? null)) {
            $this->checkBusinessHours($request->input('business_hours'));
        }
        $workspace = $current->get();
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }
        if (array_key_exists('business_hours', $data)) {
            $settings = (array) ($workspace->settings ?? []);
            $settings['business_hours'] = is_array($data['business_hours']) ? BusinessHours::normalize($data['business_hours']) : null;
            $data['settings'] = array_filter($settings, fn ($v) => $v !== null);
            unset($data['business_hours']);
        }
        $workspace = $update->handle($workspace, $data);

        return response()->json(Presenters::workspace($workspace, $current->role()));
    }

    /** GET /api/w/{workspace}/currency-change?to=USD — qué pasaría al cambiar la moneda (0.76.0), antes de guardarla. */
    public function currencyChange(Request $request, CurrentWorkspace $current, CurrencyChange $change): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['to' => ['required', 'string', 'regex:/^[A-Za-z]{3}$/']]);

        return response()->json($change->preview($current->get(), $data['to']));
    }

    /**
     * Cada día abierto cierra después de abrir y al menos un día abre (en el horario por día; lo de antes ya lo revisan
     * las reglas de `days`, `start` y `end`).
     */
    private function checkBusinessHours(mixed $input): void
    {
        $input = is_array($input) ? $input : [];
        if (BusinessHours::isLegacy($input)) {
            return;
        }
        $errors = [];
        foreach (BusinessHours::DAYS as $key) {
            $value = $input[$key] ?? null;
            if (is_string($value) && preg_match('/^(\d\d:\d\d)-(\d\d:\d\d)$/', $value, $m) === 1 && $m[1] >= $m[2]) {
                $errors['business_hours.'.$key] = __('La hora de cierre debe ser después de la de apertura.');
            }
        }
        if ($errors === [] && BusinessHours::openDays(BusinessHours::normalize($input)) === []) {
            $errors['business_hours'] = __('Elige al menos un día de atención.');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
