<?php

use App\Domain\Templates\Http\EmailCatalogController;
use App\Domain\Templates\Http\TemplateController;
use App\Domain\Templates\Http\WhatsAppComposeController;
use Illuminate\Support\Facades\Route;

/*
 * Plantillas y contenido (modulos.md M08). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('templates', [TemplateController::class, 'index']);
Route::post('templates', [TemplateController::class, 'store']);
Route::post('templates/preview', [TemplateController::class, 'previewDraft']);
Route::post('templates/test-send', [TemplateController::class, 'testSend'])->middleware('throttle:10,1');
Route::get('templates/variables', [TemplateController::class, 'variables']);
// El carrusel de productos del correo: listas, categorías y productos para elegir en el editor (0.34.0).
Route::get('templates/catalog', [EmailCatalogController::class, 'show']);
Route::get('templates/library', [TemplateController::class, 'library']);
// Galería por objetivo y vertical (rediseño v2 §11.5); se instala con POST templates/library/{key}.
Route::get('templates/gallery', [TemplateController::class, 'gallery']);
Route::get('templates/library/{key}/preview', [TemplateController::class, 'libraryPreview'])->where('key', '[a-z0-9_]+');
Route::post('templates/library/{key}', [TemplateController::class, 'install'])->where('key', '[a-z0-9_]+');
Route::get('templates/wa-sources', [TemplateController::class, 'waSources']);
Route::get('templates/business-profile', [TemplateController::class, 'businessProfile']);
Route::put('templates/business-profile', [TemplateController::class, 'updateBusinessProfile']);
// «En blanco» no crea nada hasta el primer guardado (0.84.0).
Route::get('templates/blank', [TemplateController::class, 'blank']);
Route::get('templates/{template}', [TemplateController::class, 'show']);
Route::patch('templates/{template}', [TemplateController::class, 'update']);
Route::delete('templates/{template}', [TemplateController::class, 'destroy']);
Route::post('templates/{template}/duplicate', [TemplateController::class, 'duplicate']);
// «Guardar como plantilla» del mensaje de una campaña (0.62.0).
Route::post('templates/{template}/save-as-template', [TemplateController::class, 'saveAsTemplate']);
Route::post('templates/{template}/preview', [TemplateController::class, 'preview']);
// El WhatsApp en una sola pantalla (0.28.0, M2 y M9).
Route::get('templates/{template}/whatsapp/numbers', [WhatsAppComposeController::class, 'numbers']);
Route::post('templates/{template}/whatsapp/submit', [WhatsAppComposeController::class, 'submit'])->middleware('throttle:20,1');
Route::post('templates/{template}/test-whatsapp', [WhatsAppComposeController::class, 'test'])->middleware('throttle:10,1');
