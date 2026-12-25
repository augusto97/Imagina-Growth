<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push\Http;

use App\Domain\Messaging\Push\Queries\PushStats;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * «En tu web» → «Avisos del navegador» (0.57.0, modulos.md M07). `GET onsite/push` (`ws.viewWorkspace`) y
 * `PUT onsite/push` (`ws.manageMarketing`, auditoría `push.settings_saved`): los ajustes (`ShopperPush::settings`), los
 * topes de los textos y de envío, si el negocio puede usarlo (`unavailable_reason`: `no_store` o `plan`), las tiendas con
 * un plugin anterior al 0.1.20 y las cifras de 30 días (`PushStats`). No se enciende sin tienda ni plan (422 `enabled`).
 */
final class PushSettingsController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function show(): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');

        return response()->json($this->payload($this->current->get()));
    }

    public function update(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $limits = ShopperPush::LIMITS;
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'ask' => ['required', 'array'],
            'ask.cart' => ['required', 'boolean'],
            'ask.watch' => ['required', 'boolean'],
            'prompt' => ['required', 'array'],
            'prompt.title' => ['required', 'string', 'max:'.$limits['title']],
            'prompt.body' => ['required', 'string', 'max:'.$limits['body']],
            'prompt.accept' => ['required', 'string', 'max:'.$limits['button']],
            'prompt.dismiss' => ['required', 'string', 'max:'.$limits['button']],
        ]);
        $workspace = $this->current->get();
        if ($data['enabled'] === true && ($reason = ShopperPush::unavailableReason($workspace)) !== null) {
            throw ValidationException::withMessages(['enabled' => $reason === 'plan'
                ? __('Tu plan no incluye las herramientas para tu web.')
                : __('Conecta una tienda WooCommerce para usar los avisos del navegador.')]);
        }
        $before = ShopperPush::settings($workspace);
        $after = ShopperPush::save($workspace, $data);
        $changed = array_keys(array_filter([
            'enabled' => $before['enabled'] !== $after['enabled'],
            'ask' => $before['ask'] !== $after['ask'],
            'prompt' => $before['prompt'] !== $after['prompt'],
        ]));
        $audit->handle('push.settings_saved', null, ['enabled' => $after['enabled'], 'ask' => $after['ask'], 'changed' => $changed], $workspace->id);

        return response()->json($this->payload($workspace));
    }

    /** @return array<string, mixed> */
    private function payload(Workspace $workspace): array
    {
        $old = Site::query()->whereCan(SiteCapabilities::PUSH)->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])
            ->orderBy('created_at')->get()
            ->filter(fn (Site $s) => PluginRelease::behind($s, PluginRelease::SHOPPER_PUSH))
            ->map(fn (Site $s) => ['id' => $s->publicId(), 'name' => (string) ($s->name ?: $s->host), 'plugin_version' => $s->getAttribute('plugin_version')])
            ->values()->all();
        $reason = ShopperPush::unavailableReason($workspace);

        return [
            'settings' => ShopperPush::settings($workspace),
            'limits' => ShopperPush::LIMITS + ['per_day' => ShopperPush::PUSH_PER_DAY, 'per_week' => ShopperPush::PUSH_PER_WEEK],
            'available' => $reason === null,
            'unavailable_reason' => $reason,
            'plugin' => ['min' => PluginRelease::SHOPPER_PUSH, 'old_sites' => $old],
            'stats' => PushStats::for($workspace),
        ];
    }
}
