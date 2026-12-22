<?php

use App\Domain\Bookings\Http\Public\GoogleCallbackController;
use App\Domain\Connections\Http\OAuthCallbackController;
use App\Domain\Messaging\Http\ImaginaWhatsCallbackController;
use Illuminate\Support\Facades\Route;

// Enlace del correo «olvidé mi contraseña»: Fortify no registra vistas, así que la
// ruta con nombre password.reset la atiende la SPA (/restablecer/{token}?email=…).
Route::get('/restablecer/{token}', fn () => view('app'))->name('password.reset');

// Vuelta del consentimiento de Meta, Google y TikTok (Conexiones con un clic): con la sesión, para amarrar el state
// a la persona que empezó. Es la URL de retorno que se registra en cada app ({APP_URL}/oauth/{proveedor}/callback).
Route::get('/oauth/{provider}/callback', OAuthCallbackController::class)->whereIn('provider', ['meta', 'google', 'tiktok', 'microsoft', 'linkedin'])->middleware('throttle:30,1');

// Vuelta de la autorización de Imagina Whats (0.34.0, A14): conectar sin copiar la clave. Se registra en Imagina Whats
// como {APP_URL}/oauth/imagina-whats/callback.
Route::get('/oauth/imagina-whats/callback', ImaginaWhatsCallbackController::class)->middleware('throttle:30,1');

// Vuelta de Google Calendar con el cliente propio de la agenda (0.42.0): con la sesión, para amarrar el state de un solo
// uso a la persona que empezó (OAuthStates). La ruta es la de siempre, la registrada en ese cliente de Google.
Route::get('/p/_google/calendar/callback', GoogleCallbackController::class)->middleware('throttle:30,1');

// SPA: cualquier ruta que no sea de la API, la autenticación, la ingesta, Horizon
// o los endpoints públicos de routes/public (c/ enlaces, u/ bajas, r/ reseñas, m/ archivos de la bandeja, envio/ la página
// del envío, feeds/ el feed de reseñas para Google, creadores,
// preferencias, webhooks, marca/ y el favicon y los manifiestos de la marca de la plataforma, y las páginas legales legal/).
Route::get('/{any?}', fn () => view('app'))
    ->where('any', '^(?!api|auth|v1|p/|pagar/|c/|u/|r/|m/|envio/|feeds/|marca/|onsite-preview/|legal/|favicon\.ico$|inbox(?:-light|-dark)?\.webmanifest$|oauth/|\.well-known/|creadores|preferencias|webhooks|internal|health|sanctum|horizon|up|build).*$');
