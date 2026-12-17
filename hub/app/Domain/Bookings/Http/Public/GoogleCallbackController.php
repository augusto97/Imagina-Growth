<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Google\GoogleCalendar;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\OAuthStates;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GET /p/_google/calendar/callback — vuelta del consentimiento de Google Calendar de una persona de la agenda (M18),
 * con el cliente propio de la agenda. Va en el grupo `web` (routes/web.php, 0.42.0): necesita la sesión para amarrar
 * el `state` a la persona que empezó. La ruta no cambia: es la que está registrada en ese cliente de Google.
 *
 * 1. El `state` es válido, no vencido, no usado y de la misma persona (OAuthStates, clave `GoogleCalendar::STATE_KEY`).
 * 2. La persona sigue en el espacio de trabajo con `manageServices` (y 2FA si su rol lo exige).
 * 3. Si canceló allá vuelve con `google=cancelado`; si no, canjea el código y guarda el token cifrado.
 */
final class GoogleCallbackController
{
    public function __invoke(Request $request, OAuthStates $states, GoogleCalendar $google, CurrentWorkspace $current, RecordAuditLog $audit): RedirectResponse
    {
        $user = $request->user();
        $userId = $user instanceof User ? (string) $user->getAuthIdentifier() : null;
        $state = $states->consume((string) $request->query('state', ''), GoogleCalendar::STATE_KEY, $userId);
        $workspace = $state !== null ? Workspace::query()->find($state['workspace_id']) : null;
        if ($state === null || $workspace === null || ! $user instanceof User) {
            Log::notice('bookings.google_invalid_state', ['signed_in' => $user !== null]);

            return redirect()->to(rtrim((string) config('app.url'), '/').'/');
        }
        $panel = rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId().'/agenda?pestana=personas&google=';
        $role = ResolveWorkspace::roleFor($user, $workspace);
        if ($role === null || ! $role->can('manageServices') || TwoFactorRequirement::missing($user, $role)) {
            return redirect()->to($panel.'error&motivo=forbidden');
        }
        $code = $request->query('code');
        $error = $request->query('error');
        if (is_string($error) && $error !== 'access_denied' && ConnectionError::code($error) !== null) {
            return redirect()->to($panel.'error&motivo=provider&detalle='.$error);
        }
        if ($error !== null || ! is_string($code) || $code === '') {
            return redirect()->to($panel.'cancelado');
        }
        $staffId = $state['payload']['staff'] ?? null;
        $verifier = is_string($state['payload']['code_verifier'] ?? null) ? $state['payload']['code_verifier'] : null;

        return $current->run($workspace, function () use ($staffId, $google, $code, $verifier, $panel, $audit, $workspace, $user): RedirectResponse {
            $staff = is_string($staffId) ? BookingStaff::query()->find($staffId) : null;
            if ($staff === null) {
                return redirect()->to($panel.'error&motivo=asset');
            }
            try {
                $google->connect($staff, $code, $verifier);
            } catch (Throwable $e) {
                $detail = $e instanceof ConnectionError ? $e->detail : null;
                Log::warning('bookings.google_connect_failed', ['staff' => $staff->publicId(), 'error' => $e::class, 'detail' => $detail]);

                return redirect()->to($panel.'error&motivo=exchange'.($detail !== null ? '&detalle='.$detail : ''));
            }
            $audit->handle('booking_staff.calendar_connected', $staff, [], $workspace->id, null, $user->id);

            return redirect()->to($panel.'ok');
        });
    }
}
