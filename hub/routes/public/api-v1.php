<?php

use App\Domain\Api\Http\Middleware\AuthenticateApiClient;
use App\Domain\Api\Http\Middleware\FormatApiErrors;
use App\Domain\Api\Http\Middleware\Idempotent;
use App\Domain\Api\Http\Middleware\RequireScope;
use App\Domain\Api\Http\Middleware\ThrottleApiClient;
use App\Domain\Api\Http\V1\AnalyticsController;
use App\Domain\Api\Http\V1\AppointmentsController;
use App\Domain\Api\Http\V1\CampaignsController;
use App\Domain\Api\Http\V1\CasesController;
use App\Domain\Api\Http\V1\ContactsController;
use App\Domain\Api\Http\V1\ConversationsController;
use App\Domain\Api\Http\V1\EventsController;
use App\Domain\Api\Http\V1\LeadsController;
use App\Domain\Api\Http\V1\MeController;
use App\Domain\Api\Http\V1\OrdersController;
use App\Domain\Api\Http\V1\PackagesController;
use App\Domain\Api\Http\V1\PaymentLinksController;
use App\Domain\Api\Http\V1\SegmentsController;
use App\Domain\Api\Http\V1\VitalsController;
use App\Domain\Api\Support\ApiError;
use App\Domain\Webhooks\Http\WebhookApiController;
use App\Providers\SecurityAuthServiceProvider;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

/*
 * API pública v1 (M19, docs/api-publica.md): token del espacio de trabajo
 * (`Authorization: Bearer igr_…`) con alcances, límite por minuto, errores
 * `{error: {code, message, fields?}}` y `Idempotency-Key` en las escrituras.
 * Sin sesión ni CSRF. La documenta Scramble (`api_path = api/v1`).
 */

$scope = fn (string $s): string => RequireScope::class.':'.$s;

Route::prefix('api/v1')
    // 0.67.0 (A14): el tope de tokens malos por red va antes de autenticar (los tokens que sirven no cuentan).
    ->middleware([FormatApiErrors::class, 'throttle:'.SecurityAuthServiceProvider::API_UNAUTHENTICATED, AuthenticateApiClient::class, ThrottleApiClient::class, SubstituteBindings::class])
    ->name('api.v1.')
    ->group(function () use ($scope): void {
        Route::get('me', MeController::class)->name('me');

        Route::get('contacts', [ContactsController::class, 'index'])->middleware($scope('contacts:read'))->name('contacts.index');
        Route::post('contacts', [ContactsController::class, 'upsert'])->middleware([$scope('contacts:write'), Idempotent::class])->name('contacts.upsert');
        Route::get('contacts/{contact}', [ContactsController::class, 'show'])->middleware($scope('contacts:read'))->name('contacts.show');

        Route::post('events', [EventsController::class, 'store'])->middleware([$scope('events:write'), Idempotent::class])->name('events.store');
        Route::post('vitals', [VitalsController::class, 'store'])->middleware([$scope('events:write'), Idempotent::class])->name('vitals.store');

        Route::get('orders', [OrdersController::class, 'index'])->middleware($scope('orders:read'))->name('orders.index');
        Route::get('orders/{order}', [OrdersController::class, 'show'])->middleware($scope('orders:read'))->name('orders.show');

        Route::get('segments', [SegmentsController::class, 'index'])->middleware($scope('segments:read'))->name('segments.index');
        Route::get('segments/{segment}', [SegmentsController::class, 'show'])->middleware($scope('segments:read'))->name('segments.show');

        Route::post('campaigns', [CampaignsController::class, 'store'])->middleware([$scope('campaigns:write'), Idempotent::class])->name('campaigns.store');

        Route::get('leads', [LeadsController::class, 'index'])->middleware($scope('leads:read'))->name('leads.index');
        Route::post('leads', [LeadsController::class, 'store'])->middleware([$scope('leads:write'), Idempotent::class])->name('leads.store');
        Route::get('leads/lost-reasons', [LeadsController::class, 'lostReasons'])->middleware($scope('leads:read'))->name('leads.lost-reasons');
        Route::get('leads/{lead}', [LeadsController::class, 'show'])->middleware($scope('leads:read'))->name('leads.show');
        Route::patch('leads/{lead}', [LeadsController::class, 'update'])->middleware([$scope('leads:write'), Idempotent::class])->name('leads.update');

        // Los chats, la agenda y los cobros desde otro sistema (0.80.0), con las mismas reglas que el panel.
        Route::get('conversations', [ConversationsController::class, 'index'])->middleware($scope('conversations:read'))->name('conversations.index');
        Route::get('conversations/{conversation}', [ConversationsController::class, 'show'])->middleware($scope('conversations:read'))->name('conversations.show');
        Route::get('conversations/{conversation}/messages', [ConversationsController::class, 'messages'])->middleware($scope('conversations:read'))->name('conversations.messages');
        Route::get('conversations/{conversation}/templates', [ConversationsController::class, 'templates'])->middleware($scope('conversations:read'))->name('conversations.templates');
        Route::post('conversations/{conversation}/messages', [ConversationsController::class, 'send'])->middleware([$scope('conversations:write'), Idempotent::class])->name('conversations.send');

        Route::get('booking-services', [AppointmentsController::class, 'services'])->middleware($scope('appointments:read'))->name('booking-services.index');
        Route::get('booking-services/{service}/slots', [AppointmentsController::class, 'slots'])->middleware($scope('appointments:read'))->name('booking-services.slots');
        Route::get('appointments', [AppointmentsController::class, 'index'])->middleware($scope('appointments:read'))->name('appointments.index');
        Route::post('appointments', [AppointmentsController::class, 'store'])->middleware([$scope('appointments:write'), Idempotent::class])->name('appointments.store');
        Route::get('appointments/{appointment}', [AppointmentsController::class, 'show'])->middleware($scope('appointments:read'))->name('appointments.show');
        Route::post('appointments/{appointment}/reschedule', [AppointmentsController::class, 'reschedule'])->middleware([$scope('appointments:write'), Idempotent::class])->name('appointments.reschedule');
        Route::post('appointments/{appointment}/cancel', [AppointmentsController::class, 'cancel'])->middleware([$scope('appointments:write'), Idempotent::class])->name('appointments.cancel');

        // Paquetes de sesiones (0.83.0): los que se venden y los ya comprados, solo para leer.
        Route::get('booking-packages', [PackagesController::class, 'index'])->middleware($scope('appointments:read'))->name('booking-packages.index');
        Route::get('package-purchases', [PackagesController::class, 'purchases'])->middleware($scope('appointments:read'))->name('package-purchases.index');
        Route::get('package-purchases/{purchase}', [PackagesController::class, 'purchase'])->middleware($scope('appointments:read'))->name('package-purchases.show');

        Route::get('payment-links', [PaymentLinksController::class, 'index'])->middleware($scope('payments:read'))->name('payment-links.index');
        Route::post('payment-links', [PaymentLinksController::class, 'store'])->middleware([$scope('payments:write'), Idempotent::class])->name('payment-links.store');
        Route::get('payment-links/{link}', [PaymentLinksController::class, 'show'])->middleware($scope('payments:read'))->name('payment-links.show');

        // Los casos (0.94.0): se leen con lo que el cliente también ve y se abren por la misma puerta que en el panel.
        Route::get('cases', [CasesController::class, 'index'])->middleware($scope('cases:read'))->name('cases.index');
        Route::post('cases', [CasesController::class, 'store'])->middleware([$scope('cases:write'), Idempotent::class])->name('cases.store');
        Route::get('cases/{case}', [CasesController::class, 'show'])->middleware($scope('cases:read'))->name('cases.show');

        Route::get('analytics/catalog', [AnalyticsController::class, 'catalog'])->middleware($scope('analytics:read'))->name('analytics.catalog');
        Route::post('analytics/query', [AnalyticsController::class, 'query'])->middleware($scope('analytics:read'))->name('analytics.query');
        Route::get('analytics/kpis', [AnalyticsController::class, 'kpis'])->middleware($scope('analytics:read'))->name('analytics.kpis');

        // Suscripciones REST de Zapier, Make y n8n (docs/api-publica.md §10).
        Route::get('webhooks', [WebhookApiController::class, 'index'])->middleware($scope('webhooks:manage'))->name('webhooks.index');
        Route::post('webhooks', [WebhookApiController::class, 'store'])->middleware([$scope('webhooks:manage'), Idempotent::class])->name('webhooks.store');
        Route::delete('webhooks/{webhook}', [WebhookApiController::class, 'destroy'])->middleware($scope('webhooks:manage'))->name('webhooks.destroy');

        Route::fallback(fn () => ApiError::make(404, 'not_found', __('Esa ruta no existe en la API v1.')));
    });
