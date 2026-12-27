<?php

use App\Domain\Api\Http\Spa\EcosystemConsentController;
use App\Domain\Api\Http\Spa\McpOAuthController;
use App\Domain\Platform\Http\ImpersonationController;
use App\Http\Controllers\Connector\ExchangeController;
use App\Http\Controllers\Spa\AuditLogController;
use App\Http\Controllers\Spa\ContactController;
use App\Http\Controllers\Spa\EmailChangeController;
use App\Http\Controllers\Spa\GettingStartedController;
use App\Http\Controllers\Spa\InvitationController;
use App\Http\Controllers\Spa\LeaveWorkspaceController;
use App\Http\Controllers\Spa\MailSignatureController;
use App\Http\Controllers\Spa\MeController;
use App\Http\Controllers\Spa\MemberController;
use App\Http\Controllers\Spa\MenuNoticeController;
use App\Http\Controllers\Spa\OverviewController;
use App\Http\Controllers\Spa\SessionController;
use App\Http\Controllers\Spa\SiteController;
use App\Http\Controllers\Spa\WorkspaceClosureController;
use App\Http\Controllers\Spa\WorkspaceController;
use App\Http\Middleware\LimitPanelAi;
use App\Http\Middleware\ResolveWorkspace;
use App\Providers\SecurityAuthServiceProvider;
use Illuminate\Support\Facades\Route;

/*
 * API interna de la SPA (/api/...) con sesión de Sanctum, y el canje del
 * código de conexión del connector (api-connector.md §3.3).
 */

Route::post('connect/exchange', ExchangeController::class)->middleware('throttle:connect');

Route::get('invitations/{token}', [InvitationController::class, 'show'])->middleware('throttle:30,1');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('me', MeController::class);
    // 0.20.0: la persona cerró el aviso de que el menú cambió (una sola vez, en todos sus espacios).
    Route::post('me/menu-notice', MenuNoticeController::class)->middleware('throttle:30,1');
    // 0.68.0: «Volver a mi cuenta» desde la cuenta de otra persona (Impersonations).
    Route::post('impersonation/leave', [ImpersonationController::class, 'leave'])->middleware('throttle:30,1');
    // 0.34.0 (A14): las sesiones abiertas de la persona, en Seguridad.
    Route::get('me/sessions', [SessionController::class, 'index']);
    Route::delete('me/sessions/{session}', [SessionController::class, 'destroy'])->middleware('throttle:30,1');
    Route::post('me/sessions/close-others', [SessionController::class, 'closeOthers'])->middleware('throttle:10,1');
    // Mi cuenta (0.81.0): confirmar o cancelar el correo nuevo y salir de un negocio por cuenta propia.
    Route::post('me/email/confirm', [EmailChangeController::class, 'confirm'])->middleware('throttle:10,1');
    Route::delete('me/email', [EmailChangeController::class, 'destroy'])->middleware('throttle:10,1');
    Route::get('me/mail-signature', [MailSignatureController::class, 'show']);
    Route::put('me/mail-signature', [MailSignatureController::class, 'update'])->middleware('throttle:30,1');
    Route::delete('me/workspaces/{workspace}', LeaveWorkspaceController::class)->middleware('throttle:10,1');
    // 0.67.0 (A7/D4): con tope por persona (además del de cuentas propias de CreateWorkspace).
    Route::post('workspaces', [WorkspaceController::class, 'store'])->middleware('throttle:'.SecurityAuthServiceProvider::WORKSPACE_CREATE);
    // 0.34.0 (A14): la pantalla «Conectar un producto de Imagina» (docs/api-publica.md §8.1).
    Route::get('ecosystem/authorize', EcosystemConsentController::class)->middleware('throttle:60,1');
    // Conectar Claude con OAuth (0.34.0, A14): la solicitud pendiente y cancelarla; aprobar va con el negocio elegido.
    Route::get('mcp/oauth/request', [McpOAuthController::class, 'show'])->middleware('throttle:60,1');
    Route::post('mcp/oauth/deny', [McpOAuthController::class, 'deny'])->middleware('throttle:20,1');
    Route::post('invitations/{token}/accept', [InvitationController::class, 'accept']);

    // 0.84.0: lo que se le pide a la IA desde el panel tiene plazo y cupo (LimitPanelAi).
    Route::prefix('w/{workspace}')->middleware([ResolveWorkspace::class, LimitPanelAi::class])->group(function (): void {
        Route::get('/', [WorkspaceController::class, 'show']);
        Route::patch('/', [WorkspaceController::class, 'update']);
        Route::get('currency-change', [WorkspaceController::class, 'currencyChange']);
        // 0.34.0 (A14): «Cerrar este negocio» y volver a abrirlo dentro de los 30 días (solo el dueño).
        Route::post('close', [WorkspaceClosureController::class, 'close'])->middleware('throttle:5,1');
        Route::post('reopen', [WorkspaceClosureController::class, 'reopen'])->middleware('throttle:5,1');
        Route::get('overview', OverviewController::class);
        Route::get('getting-started', GettingStartedController::class);

        Route::get('members', [MemberController::class, 'index']);
        Route::patch('members/{member}', [MemberController::class, 'update']);
        Route::delete('members/{member}', [MemberController::class, 'destroy']);
        // 0.67.0 (A16): invitar, reenviar y cancelar con un tope por persona y negocio (cada invitación es un correo).
        Route::post('invitations', [MemberController::class, 'invite'])->middleware('throttle:'.SecurityAuthServiceProvider::INVITATIONS);
        Route::post('invitations/{invitation}/resend', [MemberController::class, 'resendInvitation'])->middleware(['throttle:30,1', 'throttle:'.SecurityAuthServiceProvider::INVITATIONS]);
        Route::delete('invitations/{invitation}', [MemberController::class, 'revokeInvitation'])->middleware('throttle:'.SecurityAuthServiceProvider::INVITATIONS);

        Route::get('sites', [SiteController::class, 'index']);
        Route::get('sites/removed', [SiteController::class, 'removed']);
        Route::get('sites/{site}/sales', [SiteController::class, 'sales']);
        Route::put('sites/{site}/sales', [SiteController::class, 'saveSales'])->middleware('throttle:20,1');
        Route::get('sites/connect-options', [SiteController::class, 'connectOptions']);
        Route::post('sites/connect-codes', [SiteController::class, 'connectCode']);
        Route::get('sites/{site}', [SiteController::class, 'show']);
        Route::delete('sites/{site}', [SiteController::class, 'destroy']);
        Route::post('sites/{site}/rotate-secret', [SiteController::class, 'rotate']);
        Route::post('sites/{site}/disconnect', [SiteController::class, 'disconnect']);
        Route::put('sites/{site}/addresses/{address}', [SiteController::class, 'address'])->middleware('throttle:20,1');
        Route::post('sites/{site}/commands/{command}', [SiteController::class, 'command'])->where('command', '[a-z_.]+');

        Route::get('contacts', [ContactController::class, 'index']);
        Route::get('contacts/search', [ContactController::class, 'search'])->middleware('throttle:120,1');
        Route::get('audit-logs', [AuditLogController::class, 'index']);
        Route::get('audit-logs/export', [AuditLogController::class, 'export'])->middleware('throttle:10,1');

        // Cada módulo agrega sus rutas del espacio de trabajo en routes/api/<módulo>.php.
        foreach (glob(__DIR__.'/api/*.php') ?: [] as $file) {
            require $file;
        }
    });
});
