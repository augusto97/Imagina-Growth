<?php

use App\Domain\Capture\Http\Public\WidgetClaimController;
use App\Domain\Onsite\Http\Public\OnsitePublicController;
use App\Domain\Onsite\Http\Public\WidgetImageController;
use App\Domain\Onsite\Support\WidgetImages;
use Illuminate\Support\Facades\Route;

/*
 * M12, captación en el sitio (api-connector.md §8.3). `widgets.json` lo sirve
 * PublicWidgetsController (routes/ingest.php) junto con la encuesta; el OPTIONS de
 * CORS de /p/* también vive allá. El doble opt-in va bajo /p/ porque la SPA atiende
 * las demás rutas (routes/web.php).
 */

Route::get('p/{publicKey}/visitor.json', [OnsitePublicController::class, 'visitor']);
Route::post('p/{publicKey}/widgets/{widgetId}/submit', [OnsitePublicController::class, 'submit']);
// 0.84.0: el cupón que la tienda no alcanzó a crear durante el envío.
Route::get('p/{publicKey}/coupons/{coupon}', [OnsitePublicController::class, 'coupon'])->where('coupon', 'cpn_[0-9A-Za-z]{26}');
// 0.67.0 (B11): el GET muestra el botón y el POST confirma (los escáneres de enlaces abren el GET solos).
Route::match(['GET', 'POST'], 'p/{publicKey}/confirmar/{token}', [OnsitePublicController::class, 'confirm'])->where('token', '[A-Za-z0-9_\-]+\.[a-f0-9]{32}');

// «Recíbelo por WhatsApp» (0.30.0, W3): el toque del botón con el código del mensaje prellenado.
Route::post('p/{publicKey}/widgets/{widgetId}/whatsapp', WidgetClaimController::class);

// La imagen subida desde el editor de un widget (0.34.0, W11): pública como el widget, con caché larga.
Route::get('p/wi/{widget}/{name}', WidgetImageController::class)->where('widget', 'wg_[0-9A-Za-z]{26}')->where('name', WidgetImages::NAME)->middleware('throttle:600,1');
