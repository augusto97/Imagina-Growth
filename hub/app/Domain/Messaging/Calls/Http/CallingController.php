<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Http;

use App\Domain\Messaging\Calls\Actions\SyncCallingSettings;
use App\Domain\Messaging\Calls\Support\CallHours;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Calls\Support\CallingFailed;
use App\Domain\Messaging\Calls\Support\CallingRequirements;
use App\Domain\Messaging\Calls\Support\MetaCalling;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Activar las llamadas de WhatsApp en un número oficial (0.35.0, docs/diseno/llamadas-whatsapp.md §3.1): solo el dueño o
 * un administrador (`ws.manageWorkspace`), solo con el interruptor de la plataforma encendido (si no, 404) y solo en un
 * número `meta_cloud` conectado (si no, 422 en `account`). Los requisitos van en palabras (`CallingRequirements`) y no
 * se deja activar con uno que falta. Lo que se manda a Meta lo arma `SyncCallingSettings`; si Meta no lo acepta, el
 * número queda sin llamadas y el motivo vuelve en `meta`.
 */
final class CallingController
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly MetaCalling $meta,
        private readonly SyncCallingSettings $sync,
        private readonly RecordAuditLog $audit,
    ) {}

    /** GET /api/w/{ws}/channels/{id}/calling */
    public function show(string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel);
        $this->refreshTier($account);
        [$meta, $error] = $this->readMeta($account);

        return response()->json(['data' => $this->present($account, $meta, $error)]);
    }

    /** PUT /api/w/{ws}/channels/{id}/calling {enabled, callback_permission, show_icon} */
    public function update(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'callback_permission' => ['sometimes', 'boolean'],
            'show_icon' => ['sometimes', 'boolean'],
        ]);
        $before = CallingAccount::of($account);
        $values = [
            'enabled' => (bool) $data['enabled'],
            'callback_permission' => (bool) ($data['callback_permission'] ?? $before['callback_permission']),
            'show_icon' => (bool) ($data['show_icon'] ?? $before['show_icon']),
        ];
        if ($values['enabled']) {
            $this->refreshTier($account);
            [$meta] = $this->readMeta($account);
            $requirements = CallingRequirements::check($this->current->get(), $account, $meta);
            if (! CallingRequirements::ready($requirements)) {
                $missing = array_values(array_filter($requirements, fn (array $r) => $r['state'] === 'missing'));
                throw ValidationException::withMessages(['requirements' => array_map(fn (array $r) => $r['text'], $missing)]);
            }
        }
        CallingAccount::remember($account, $values);
        try {
            $this->sync->handle($this->current->get(), $account->refresh());
        } catch (CallingFailed $e) {
            if ($values['enabled']) {
                // Meta no lo aceptó: el número queda sin llamadas, así no suena nada que Meta no va a pasar.
                CallingAccount::remember($account->refresh(), ['enabled' => false]);
            }
            Log::warning('igr.calls.settings_failed', ['account' => $account->id, 'code' => $e->metaCode]);
            throw ValidationException::withMessages(['meta' => $e->getMessage()]);
        }
        $this->audit->handle('channel.calling_saved', $account, $values, $this->current->id());

        return response()->json(['data' => $this->present($account->refresh(), null, null)]);
    }

    /**
     * @param  array{calling: array<string, mixed>, restrictions: list<array{type: string, reason: string|null, expiration: string|null}>}|null  $meta
     * @return array<string, mixed>
     */
    private function present(ChannelAccount $account, ?array $meta, ?string $error): array
    {
        $workspace = $this->current->get();
        $hours = BusinessHours::orDefault($workspace);
        $saved = CallingAccount::of($account);
        $requirements = CallingRequirements::check($workspace, $account, $meta);

        return [
            'account' => ['id' => $account->publicId(), 'name' => $account->display_name],
            'enabled' => $saved['enabled'],
            'callback_permission' => $saved['callback_permission'],
            'show_icon' => $saved['show_icon'],
            'synced_at' => $saved['synced_at'],
            'last_error' => $saved['last_error'],
            'requirements' => $requirements,
            'ready' => CallingRequirements::ready($requirements),
            'hours' => [
                'text' => BusinessHours::openDays($hours) === [] ? null : BusinessHours::describe($hours),
                'holidays' => count(CallHours::holidays($workspace)),
                'closed_on_holidays' => BusinessHours::closedOnHolidays($hours),
            ],
            'meta_status' => is_string($meta['calling']['status'] ?? null) ? strtoupper((string) $meta['calling']['status']) : null,
            'meta_error' => $error,
            'ring' => [
                'assignee_seconds' => (int) config('igr-messaging.meta.calls.ring_assignee_seconds', 15),
                'timeout_seconds' => (int) config('igr-messaging.meta.calls.ring_timeout_seconds', 45),
            ],
        ];
    }

    /**
     * Lo que Meta tiene del número. Si no se puede leer, los requisitos de Meta quedan sin saber y el motivo vuelve aparte.
     *
     * @return array{0: array{calling: array<string, mixed>, restrictions: list<array{type: string, reason: string|null, expiration: string|null}>}|null, 1: string|null}
     */
    private function readMeta(ChannelAccount $account): array
    {
        try {
            return [$this->meta->settings($account), null];
        } catch (CallingFailed $e) {
            return [null, $e->getMessage()];
        }
    }

    /** El límite diario del número, si todavía no se sabe (lo da Meta con los datos del número). */
    private function refreshTier(ChannelAccount $account): void
    {
        if ($account->messaging_limit_tier !== null && $account->messaging_limit_tier !== '') {
            return;
        }
        try {
            $info = app(MetaCloudDriver::class)->phoneInfo($account);
        } catch (\Throwable) {
            return;
        }
        if ($info['messaging_limit_tier'] !== null) {
            $account->forceFill(['messaging_limit_tier' => $info['messaging_limit_tier']])->save();
        }
    }

    private function find(string $publicId): ChannelAccount
    {
        abort_unless(CallingAccount::platformOn(), 404);
        $account = ChannelAccount::findByPublicId($publicId) ?? abort(404);
        if (! CallingAccount::supports($account)) {
            throw ValidationException::withMessages(['account' => __('Las llamadas de WhatsApp solo funcionan con un número oficial de WhatsApp conectado.')]);
        }

        return $account;
    }
}
