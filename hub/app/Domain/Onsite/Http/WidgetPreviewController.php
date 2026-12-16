<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Http;

use App\Domain\Onsite\Actions\CreateWidget;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Preview\WidgetBundles;
use App\Domain\Onsite\Preview\WidgetPreview;
use App\Domain\Onsite\Support\WidgetTemplates;
use App\Domain\Onsite\Support\WidgetValidator;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * POST onsite/widgets/{widget}/preview {variants, consent_config, coupon_config, quiz, site_id, variant, page}: el
 * borrador sin guardar pintado con el paquete del plugin (W1, 0.30.0), como HTML para el `srcdoc` del editor. Valida
 * igual que guardar (422 con el motivo) y no guarda nada. Quien ve el widget puede verlo (viewDashboards). Sin los
 * paquetes en el servidor responde `html: null` con `reason: bundles_missing`.
 *
 * GET onsite/templates/{key}/preview?page= (0.34.0, W11): la miniatura real de una plantilla de la galería, el widget
 * que crearía «Usar» pintado igual (sin guardar nada). El chat de la web no tiene miniatura (`reason: not_available`).
 *
 * `page` (0.61.0): `product` (la ficha de una tienda, la de siempre) o `service` (la página de un negocio de servicios,
 * sin carrito ni precio): el panel manda `service` cuando el negocio no tiene tienda.
 */
final class WidgetPreviewController
{
    public function __invoke(Request $request, string $widget, WidgetValidator $validator, WidgetPreview $preview, CurrentWorkspace $current): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = OnsiteWidget::findByPublicId($widget);
        abort_if($model === null, 404);
        if ($model->kind === 'web_chat') {
            // El chat de la web tiene su vista previa en vivo, con el agente (features/onsite/ChatPreview.tsx).
            throw ValidationException::withMessages(['kind' => __('El chat de la web tiene su propia vista previa.')]);
        }
        if (in_array($model->kind, OnsiteWidget::CONVERSION_KINDS, true)) {
            // Conversión en la tienda (0.55.0): dependen del carrito, la ficha y las ventas reales; el editor los dibuja él
            // mismo con datos de ejemplo (features/onsite/StorePreview.tsx).
            return response()->json(['html' => null, 'reason' => 'not_available']);
        }
        if (! WidgetBundles::available()) {
            return response()->json(['html' => null, 'reason' => 'bundles_missing']);
        }
        $attributes = $validator->validate($model->load('quiz'), Arr::only($request->all(), ['site_id', 'variants', 'consent_config', 'coupon_config', 'quiz']));

        return response()->json([
            'html' => $preview->html($current->get(), $model, $attributes, max(0, min(9, $request->integer('variant'))), self::page($request)),
            'reason' => null,
        ]);
    }

    public function template(Request $request, string $key, WidgetPreview $preview, CreateWidget $create, CurrentWorkspace $current): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $kind = WidgetTemplates::kind($key);
        abort_if($kind === null, 404);
        if ($kind === 'web_chat' || in_array($kind, OnsiteWidget::CONVERSION_KINDS, true)) {
            return response()->json(['html' => null, 'reason' => 'not_available']);
        }
        if (! WidgetBundles::available()) {
            return response()->json(['html' => null, 'reason' => 'bundles_missing']);
        }
        $workspace = $current->get();

        return response()->json([
            'html' => $preview->template($workspace, $kind, $key, $create->build($kind, WidgetTemplates::overrides($key, $workspace)), self::page($request)),
            'reason' => null,
        ])->header('Cache-Control', 'private, max-age=300');
    }

    /** La página de ejemplo: la ficha de producto salvo que el panel pida la de servicios. */
    private static function page(Request $request): string
    {
        return $request->input('page') === WidgetPreview::PAGE_SERVICE ? WidgetPreview::PAGE_SERVICE : WidgetPreview::PAGE_PRODUCT;
    }
}
