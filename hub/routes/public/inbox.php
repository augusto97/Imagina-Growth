<?php

use App\Domain\Inbox\Http\Public\InboxMediaPublicController;
use Illuminate\Support\Facades\Route;

/*
 * M11 (0.9.0): el archivo que el equipo manda desde la bandeja, para que el proveedor de WhatsApp lo descargue. Lo
 * protegen la firma de la URL (un día) y el token cifrado con la ruta (InboxMedia::publicUrl).
 */
Route::get('m/{token}/{name}', InboxMediaPublicController::class)
    ->where(['token' => '[A-Za-z0-9_-]{40,600}', 'name' => '[A-Za-z0-9-]{1,60}\.[a-z0-9]{2,4}'])
    ->middleware(['signed', 'throttle:120,1'])
    ->name('inbox.media.public');
