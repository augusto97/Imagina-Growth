<?php

use App\Domain\Billing\Http\PlatformAiUsageController;
use App\Domain\Billing\Http\PlatformClientsController;
use App\Domain\Billing\Http\PlatformController;
use App\Domain\Billing\Http\PlatformDoctorController;
use App\Domain\Billing\Http\PlatformExchangeRatesController;
use App\Domain\Billing\Http\PlatformInvoicesController;
use App\Domain\Billing\Http\PlatformMailController;
use App\Domain\Billing\Http\PlatformPlansController;
use App\Domain\Billing\Http\PlatformSubscriptionsController;
use App\Domain\Platform\Http\ImpersonationController;
use App\Domain\Platform\Http\PlatformReviewAccessController;
use App\Domain\Platform\Http\PlatformSupportController;
use App\Domain\Platform\Http\PlatformTwoFactorResetController;
use App\Domain\Platform\Http\RequirePlatformTwoFactor;
use Illuminate\Support\Facades\Route;

/*
 * Panel interno de la plataforma (hub/CLAUDE.md §16): /api/platform/*, solo
 * superadmin (EnsurePlatformAdmin). Lo carga App\Domain\Billing\ModuleServiceProvider.
 */
Route::get('overview', [PlatformController::class, 'overview']);
// Resumen del negocio (0.34.0, A14): clientes, cobro, lo que se factura al mes y lo que falta por cobrar.
Route::get('summary', [PlatformController::class, 'summary']);
Route::get('health', [PlatformController::class, 'health']);
// IA (0.71.0): lo que se le paga al proveedor en el mes, lo de cada cliente y las claves propias; la lista de precios.
Route::get('ai-usage', [PlatformAiUsageController::class, 'show']);
Route::post('ai-prices/sync', [PlatformAiUsageController::class, 'syncPrices'])->middleware('throttle:6,1');
// Diagnóstico de la instalación (lo mismo que igr:doctor).
Route::get('doctor', PlatformDoctorController::class);
// Tasas de cambio contra el dólar (F11): automáticas del día y la manual por moneda.
Route::get('fx', [PlatformExchangeRatesController::class, 'index']);
Route::post('fx/refresh', [PlatformExchangeRatesController::class, 'refresh'])->middleware('throttle:6,1');
Route::put('fx/{currency}', [PlatformExchangeRatesController::class, 'update']);
Route::delete('fx/{currency}', [PlatformExchangeRatesController::class, 'destroy']);
// Correo del sistema: estado y prueba de envío.
Route::get('mail', [PlatformMailController::class, 'show']);
Route::post('mail/test', [PlatformMailController::class, 'test'])->middleware('throttle:6,1');
// Clientes (empresas): alta con espacio, plan e invitación al dueño; detalle, edición, espacios e invitaciones.
Route::post('accounts', [PlatformClientsController::class, 'store']);
Route::get('accounts/{account}', [PlatformClientsController::class, 'show']);
Route::patch('accounts/{account}', [PlatformClientsController::class, 'update']);
Route::post('accounts/{account}/workspaces', [PlatformClientsController::class, 'addWorkspace']);
Route::post('accounts/{account}/invitations', [PlatformClientsController::class, 'invite'])->middleware('throttle:30,1');
Route::delete('accounts/{account}/invitations/{invitation}', [PlatformClientsController::class, 'revokeInvitation'])->middleware('throttle:30,1');
Route::put('accounts/{account}/members/{user}', [PlatformClientsController::class, 'updateMember'])->middleware('throttle:30,1');
Route::delete('accounts/{account}/members/{user}', [PlatformClientsController::class, 'removeMember'])->middleware('throttle:30,1');
// Cuenta para el revisor de Meta o Google (0.44.1): una persona entra sin la verificación en dos pasos por unos días.
Route::put('users/{user}/review-access', [PlatformReviewAccessController::class, 'update'])->middleware([RequirePlatformTwoFactor::class, 'throttle:20,1']);
// Restablecer la verificación en dos pasos de quien perdió su celular (0.81.0, ResetTwoFactor): pide contraseña y código.
Route::post('users/{user}/reset-two-factor', [PlatformTwoFactorResetController::class, 'store'])->middleware([RequirePlatformTwoFactor::class, 'throttle:10,1']);
// Planes: crear, editar, archivar y restaurar (no se borran).
Route::get('plans', [PlatformPlansController::class, 'index']);
Route::post('plans', [PlatformPlansController::class, 'store']);
Route::post('plans/sync', [PlatformPlansController::class, 'syncMissing'])->middleware('throttle:6,1');
Route::patch('plans/{plan}', [PlatformPlansController::class, 'update']);
Route::post('plans/{plan}/{action}', [PlatformPlansController::class, 'archive'])->whereIn('action', ['archive', 'restore']);
Route::put('accounts/{account}/plan', [PlatformController::class, 'assignPlan']);
Route::put('accounts/{account}/billing-status', [PlatformController::class, 'setBillingStatus']);
Route::get('accounts/{account}/invoice-draft', [PlatformController::class, 'invoiceDraft']);
Route::post('accounts/{account}/invoices', [PlatformController::class, 'createInvoice']);
Route::put('workspaces/{workspace}/features/{feature}', [PlatformController::class, 'setFeature']);
// Entrar como una persona de un cliente (0.68.0, Impersonations): ver y usar su cuenta tal cual, con motivo, 2FA y registro.
Route::post('users/{user}/impersonate', [ImpersonationController::class, 'start'])->middleware([RequirePlatformTwoFactor::class, 'throttle:10,1']);
// Entrar como soporte a un negocio de un cliente (0.44.0, PlatformSupport): con motivo, 2FA y registro en el negocio.
Route::get('support', [PlatformSupportController::class, 'index']);
Route::post('workspaces/{workspace}/support', [PlatformSupportController::class, 'enter'])->middleware([RequirePlatformTwoFactor::class, 'throttle:20,1']);
Route::delete('workspaces/{workspace}/support', [PlatformSupportController::class, 'leave']);
Route::get('invoices/batch', [PlatformController::class, 'invoiceBatch']);
Route::post('invoices/batch', [PlatformController::class, 'issueBatch'])->middleware('throttle:6,1');
// En qué va el envío del lote (0.84.0, `InvoiceRun`) y volver a mandar las que no salieron.
Route::get('invoices/run', [PlatformController::class, 'invoiceRun']);
Route::post('invoices/run/retry', [PlatformController::class, 'retryInvoiceRun'])->middleware('throttle:6,1');
// Todas las facturas con buscador y estado (0.81.0); «undo» deshace una marcada a mano.
Route::get('invoices', [PlatformInvoicesController::class, 'index']);
Route::post('invoices/{invoice}/{action}', [PlatformInvoicesController::class, 'action'])->whereIn('action', ['send', 'paid', 'void', 'undo']);
Route::get('invoices/{invoice}/pdf', [PlatformController::class, 'invoicePdf']);
Route::post('plan-requests/{planRequest}/{action}', [PlatformController::class, 'planRequest'])->whereIn('action', ['apply', 'reject']);
// Cobros automáticos y pagos en línea de los planes (0.74.0): quién paga solo, los pagos por revisar y cancelar uno.
Route::get('subscriptions', [PlatformSubscriptionsController::class, 'index']);
Route::post('subscriptions/{subscription}/sync', [PlatformSubscriptionsController::class, 'sync'])->middleware('throttle:30,1');
Route::post('subscriptions/{subscription}/cancel', [PlatformSubscriptionsController::class, 'cancel'])->middleware('throttle:12,1');
Route::post('payments/{payment}/reviewed', [PlatformSubscriptionsController::class, 'reviewed']);
