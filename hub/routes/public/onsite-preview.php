<?php

use App\Domain\Onsite\Http\Public\WidgetBundleController;
use App\Domain\Onsite\Preview\WidgetBundles;
use Illuminate\Support\Facades\Route;

/*
 * Vista previa fiel de los widgets (W1, 0.30.0): el hub sirve los paquetes del navegador que pinta el editor. La vista
 * previa misma la arma `POST /api/w/{ws}/onsite/widgets/{id}/preview` (routes/api/onsite-preview.php).
 */

Route::get('onsite-preview/'.WidgetBundles::BOOT, [WidgetBundleController::class, 'boot']);
Route::get('onsite-preview/{file}', WidgetBundleController::class)->where('file', WidgetBundles::FILE);
