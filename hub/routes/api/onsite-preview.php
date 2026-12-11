<?php

use App\Domain\Onsite\Http\WidgetPreviewController;
use Illuminate\Support\Facades\Route;

/*
 * Vista previa fiel de un widget (W1, 0.30.0): el borrador sin guardar pintado con el paquete del plugin. Dentro de
 * /api/w/{workspace} (routes/api.php); los paquetes los sirve routes/public/onsite-preview.php.
 */

Route::post('onsite/widgets/{widget}/preview', WidgetPreviewController::class);
