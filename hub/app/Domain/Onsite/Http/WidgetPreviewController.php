<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Http;

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Preview\WidgetBundles;
use App\Domain\Onsite\Preview\WidgetPreview;
use App\Domain\Onsite\Support\WidgetValidator;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * POST onsite/widgets/{widget}/preview {variants, consent_config, coupon_config, quiz, site_id, variant}: el borrador sin
 * guardar pintado con el paquete del plugin (W1, 0.30.0), como HTML para el `srcdoc` del editor. Valida igual que
 * guardar (422 con el motivo) y no guarda nada. Quien ve el widget puede verlo (viewDashboards). Sin los paquetes en el
 * servidor responde `html: null` con `reason: bundles_missing`.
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
        if (! WidgetBundles::available()) {
            return response()->json(['html' => null, 'reason' => 'bundles_missing']);
        }
        $attributes = $validator->validate($model->load('quiz'), Arr::only($request->all(), ['site_id', 'variants', 'consent_config', 'coupon_config', 'quiz']));

        return response()->json([
            'html' => $preview->html($current->get(), $model, $attributes, max(0, min(9, $request->integer('variant')))),
            'reason' => null,
        ]);
    }
}
