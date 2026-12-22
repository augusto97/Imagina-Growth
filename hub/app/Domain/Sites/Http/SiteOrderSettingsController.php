<?php

declare(strict_types=1);

namespace App\Domain\Sites\Http;

use App\Domain\Commerce\Jobs\RecomputeSiteOrders;
use App\Domain\Commerce\Projectors\OrderProjector;
use App\Domain\Sites\Jobs\RefreshSiteConfig;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Queries\SiteOrderOptions;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Qué cuenta como venta en una tienda (0.75.0): los estados que valen como pagados, los métodos contraentrega con sus
 * propios estados y los métodos en los que la tienda confirma el pago a mano. Al guardar, el plugin recibe el cambio
 * enseguida y los pedidos ya guardados se vuelven a revisar (`RecomputeSiteOrders`), sin mandar nada otra vez a los
 * anuncios. Ver: `ws.viewSites`; cambiar: `ws.manageSites`.
 */
final class SiteOrderSettingsController
{
    public function __construct(private readonly SiteOrderOptions $options) {}

    /** GET /api/w/{workspace}/sites/{site}/order-settings */
    public function show(string $site): JsonResponse
    {
        Gate::authorize('ws.viewSites');

        return response()->json(['data' => $this->data($this->find($site))]);
    }

    /** PUT /api/w/{workspace}/sites/{site}/order-settings {paid_statuses, cod_methods, cod_paid_statuses, manual_methods} */
    public function update(Request $request, string $site, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        $model = $this->find($site);
        $status = ['string', 'regex:/^[a-z0-9_-]{1,40}$/', Rule::notIn(OrderProjector::VOID)];
        $method = ['string', 'regex:/^[A-Za-z0-9_.:-]{1,100}$/'];
        $data = $request->validate([
            'paid_statuses' => ['required', 'array', 'min:1', 'max:60'], 'paid_statuses.*' => $status,
            'cod_methods' => ['present', 'array', 'max:40'], 'cod_methods.*' => $method,
            'cod_paid_statuses' => ['required_with:cod_methods.0', 'array', 'max:60'], 'cod_paid_statuses.*' => $status,
            'manual_methods' => ['present', 'array', 'max:40'], 'manual_methods.*' => $method,
        ]);
        $list = fn (string $key): array => array_values(array_unique($data[$key] ?? []));
        $before = $model->effectiveSettings();
        if ($list('cod_methods') !== [] && $list('cod_paid_statuses') === []) {
            throw ValidationException::withMessages(['cod_paid_statuses' => __('Elige en qué estado queda cobrado un pedido contra entrega.')]);
        }
        // Lo que venía elegido y la tienda no tiene (los estados de envío, la contraentrega) no se ve en la lista: se queda,
        // por si algún día lo activa.
        $options = $this->options->for($model);
        $statuses = array_column($options['statuses'], 'id');
        $methods = array_column($options['methods'], 'id');
        $hidden = fn (string $key, array $shown): array => array_values(array_diff((array) $before[$key], $shown));
        $cod = array_values(array_unique([...$list('cod_methods'), ...$hidden('cod_gateways', $methods)]));
        $value = [
            'paid_statuses' => array_values(array_unique([...$list('paid_statuses'), ...$hidden('paid_statuses', $statuses)])),
            'cod_gateways' => $cod,
            'cod_paid_statuses' => $list('cod_paid_statuses') !== [] ? $list('cod_paid_statuses') : (array) $before['cod_paid_statuses'],
            // La contraentrega también se confirma a mano (eventos.md §5).
            'offline_gateways' => array_values(array_unique([...$list('manual_methods'), ...$cod, ...$hidden('offline_gateways', $methods)])),
        ];
        $changed = array_filter($value, fn (array $new, string $key) => self::differs($new, (array) $before[$key]), ARRAY_FILTER_USE_BOTH);
        if ($changed !== []) {
            $model->forceFill(['settings' => array_replace($model->settings ?? [], $value)])->save();
            $audit->handle('site.order_settings_saved', $model, $changed, $model->workspace_id, null, (string) $request->user()?->getAuthIdentifier());
            RefreshSiteConfig::dispatch($model->workspace_id, $model->id);
            // Un minuto después: la ingesta guarda los ajustes del sitio en memoria ese tiempo.
            RecomputeSiteOrders::dispatch($model->workspace_id, $model->id, $before)->delay(now()->addMinute());
        }

        return response()->json(['data' => $this->data($model)]);
    }

    /** @return array<string, mixed> */
    private function data(Site $site): array
    {
        $settings = $site->effectiveSettings();
        $options = $this->options->for($site);
        $statuses = array_column($options['statuses'], 'id');
        $methods = array_column($options['methods'], 'id');
        $only = fn (string $key, array $shown): array => array_values(array_intersect((array) $settings[$key], $shown));

        return [
            'from_store' => $options['from_store'],
            'statuses' => $options['statuses'],
            'methods' => $options['methods'],
            'paid_statuses' => $only('paid_statuses', $statuses),
            'cod_methods' => $only('cod_gateways', $methods),
            'cod_paid_statuses' => $only('cod_paid_statuses', $statuses),
            'manual_methods' => array_values(array_diff($only('offline_gateways', $methods), (array) $settings['cod_gateways'])),
        ];
    }

    /**
     * @param  array<mixed>  $a
     * @param  array<mixed>  $b
     */
    private static function differs(array $a, array $b): bool
    {
        return array_diff($a, $b) !== [] || array_diff($b, $a) !== [];
    }

    private function find(string $publicId): Site
    {
        return Site::findByPublicId($publicId) ?? abort(404);
    }
}
