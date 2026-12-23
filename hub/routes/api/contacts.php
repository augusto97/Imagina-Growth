<?php

use App\Domain\Contacts\Http\ContactBulkController;
use App\Domain\Contacts\Http\ContactFieldController;
use App\Domain\Contacts\Http\DuplicateController;
use App\Domain\Contacts\Http\ImportController;
use App\Domain\Contacts\Http\ManualContactController;
use App\Domain\Contacts\Http\ProfileController;
use App\Domain\Contacts\Http\RelationshipController;
use App\Domain\Contacts\Http\RelationshipTypeController;
use Illuminate\Support\Facades\Route;

// Perfil 360 (M03). La lista sigue en ContactController (routes/api.php).
// Agregar una persona a mano (K1): Personas, «Nueva cita» y «Nuevo lead».
Route::post('contacts', [ManualContactController::class, 'store'])->middleware('throttle:60,1');
Route::post('contacts/imports/preview', [ImportController::class, 'preview']);
Route::post('contacts/imports', [ImportController::class, 'store']);
Route::post('contacts/imports/history', [ImportController::class, 'history']);
Route::get('contacts/imports', [ImportController::class, 'index']);
Route::get('contacts/imports/{import}', [ImportController::class, 'show']);
// Las filas para corregir (0.78.0): las que no entraron o entraron incompletas.
Route::get('contacts/imports/{import}/issues', [ImportController::class, 'issues'])->middleware('throttle:20,1');
// Acciones masivas de la lista de personas: exportar y agregar a un grupo fijo (antes de contacts/{contact}).
Route::get('contacts/export', [ContactBulkController::class, 'export'])->middleware('throttle:20,1');
Route::post('contacts/group', [ContactBulkController::class, 'group'])->middleware('throttle:30,1');
// Poner y quitar etiquetas en lote (0.78.0).
Route::post('contacts/tags', [ContactBulkController::class, 'tags'])->middleware('throttle:30,1');
// «Guardar como grupo» (0.32.0, K13): los filtros de Personas como un grupo que se mantiene solo.
Route::post('contacts/save-as-group', [ContactBulkController::class, 'saveAsGroup'])->middleware('throttle:30,1');
// Tipos de contacto de «¿Quién es?» (0.11.0): los de fábrica y los propios del negocio.
Route::get('contacts/relationship-types', [RelationshipTypeController::class, 'index']);
Route::post('contacts/relationship-types', [RelationshipTypeController::class, 'store'])->middleware('throttle:30,1');
Route::patch('contacts/relationship-types/{key}', [RelationshipTypeController::class, 'update'])->where('key', 'c_[a-z0-9]{10}');
Route::delete('contacts/relationship-types/{key}', [RelationshipTypeController::class, 'destroy'])->where('key', 'c_[a-z0-9]{10}');
// Campos propios del contacto (0.24.0): talla, barrio… y si los llena el agente con IA (antes de contacts/{contact}).
Route::get('contacts/fields', [ContactFieldController::class, 'index']);
Route::post('contacts/fields', [ContactFieldController::class, 'store'])->middleware('throttle:30,1');
Route::patch('contacts/fields/{id}', [ContactFieldController::class, 'update'])->where('id', 'cfd_[0-9A-Z]{26}');
Route::delete('contacts/fields/{id}', [ContactFieldController::class, 'destroy'])->where('id', 'cfd_[0-9A-Z]{26}');
// Qué es el contacto para el negocio (lote 0.4.2): en lote antes de contacts/{contact}.
Route::post('contacts/relationship', [RelationshipController::class, 'bulk'])->middleware('throttle:30,1');
Route::put('contacts/{contact}/relationship', [RelationshipController::class, 'update'])->where('contact', 'ct_[0-9A-Z]{26}');
Route::get('contacts/{contact}', [ProfileController::class, 'show']);
Route::patch('contacts/{contact}', [ProfileController::class, 'update']);
Route::get('contacts/{contact}/timeline', [ProfileController::class, 'timeline']);
Route::get('contacts/{contact}/orders', [ProfileController::class, 'orders']);
Route::get('contacts/{contact}/products', [ProfileController::class, 'products']);
Route::get('contacts/{contact}/identities', [ProfileController::class, 'identities']);
Route::get('contacts/{contact}/privacy', [ProfileController::class, 'privacy']);
Route::post('contacts/{contact}/consents', [ProfileController::class, 'consent']);
Route::get('contacts/{contact}/notes', [ProfileController::class, 'notes']);
Route::post('contacts/{contact}/notes', [ProfileController::class, 'addNote']);
Route::delete('notes/{note}', [ProfileController::class, 'deleteNote']);
Route::post('notes/undo', [ProfileController::class, 'undoDeleteNote'])->middleware('throttle:60,1');
Route::post('contacts/{contact}/merge', [ProfileController::class, 'merge']);
// Posibles duplicados (0.33.0, K15).
Route::get('contacts/{contact}/duplicates', [DuplicateController::class, 'index']);
Route::post('contacts/{contact}/duplicates/dismiss', [DuplicateController::class, 'dismiss']);
Route::post('merges/{merge}/revert', [ProfileController::class, 'revert']);
