<?php

declare(strict_types=1);

namespace App\Domain\Connections\Actions;

use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Microsoft\OutlookCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Capture\LeadAds\LinkedInLeads;
use App\Domain\Connections\Assets\LinkedInAssets;
use App\Domain\Connections\Data\TokenSet;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\GoogleProvider;
use App\Domain\Connections\Providers\MicrosoftProvider;
use App\Domain\Connections\Providers\ProviderRegistry;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Messaging\Comments\Support\LinkedInPageAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Ids\PrefixedId;

/**
 * Canjea el código de la vuelta y guarda la conexión (una por espacio de trabajo, proveedor y sujeto: volver a
 * conectar reemplaza los tokens). Los tokens quedan cifrados; a la auditoría solo van el proveedor y los alcances.
 * Debe correr con el espacio de trabajo activo (CurrentWorkspace::run).
 */
final class CompleteAuthorization
{
    /** Citas futuras que se copian al calendario recién conectado. */
    private const RESYNC_MAX = 300;

    /** Alcances sin los que la conexión no sirve para nada, por uso. */
    private const REQUIRED = [
        'google:measurement' => ['https://www.googleapis.com/auth/datamanager', 'https://www.googleapis.com/auth/adwords', 'https://www.googleapis.com/auth/analytics.edit'],
        'google:calendar' => ['https://www.googleapis.com/auth/calendar.events'],
        'microsoft:calendar' => ['Calendars.ReadWrite'],
    ];

    /**
     * Alcances que hacen falta **todos** (0.69.8): Google deja desmarcar cada casilla y, sin el de disponibilidad, la
     * agenda ofrecería horarios encima de las reuniones de la persona (freeBusy no acepta `calendar.events`).
     */
    private const REQUIRED_ALL = [
        'google:calendar' => ['https://www.googleapis.com/auth/calendar.events', 'https://www.googleapis.com/auth/calendar.freebusy'],
    ];

    public function __construct(private readonly ProviderRegistry $providers, private readonly RecordAuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $state  lo que guardó StartAuthorization (`purpose`, `subject`, `code_verifier`)
     *
     * @throws ConnectionError
     */
    public function handle(string $workspaceId, string $userId, ConnectionProvider $provider, string $code, array $state): OAuthConnection
    {
        $purpose = (string) ($state['purpose'] ?? '');
        $subject = (string) ($state['subject'] ?? '');
        $tokens = $this->providers->for($provider)->exchange($code, is_string($state['code_verifier'] ?? null) ? $state['code_verifier'] : null);

        $required = self::REQUIRED[$provider->value.':'.$purpose] ?? [];
        if ($required !== [] && array_intersect($required, $tokens->scopes) === []) {
            throw new ConnectionError(__('No aceptaste los permisos que hacen falta. Vuelve a conectar y deja marcadas las casillas.'), 'scopes');
        }
        $all = self::REQUIRED_ALL[$provider->value.':'.$purpose] ?? [];
        if (array_diff($all, $tokens->scopes) !== []) {
            throw new ConnectionError(__('Google necesita los dos permisos del calendario: ver tu disponibilidad y crear los eventos de las citas. Vuelve a conectar y deja marcadas las dos casillas.'), 'scopes', false, 'calendar_scopes');
        }

        // Una cuenta de Microsoft sin buzón en la nube no tiene calendario: se dice antes de guardar nada (0.69.7).
        $outlook = $purpose === 'calendar' && $provider === ConnectionProvider::Microsoft ? app(OutlookCalendar::class)->inspect($tokens->accessToken) : null;
        if ($outlook !== null && $outlook['mailbox'] === false) {
            throw new ConnectionError(__('Esa cuenta de Microsoft no tiene un buzón de Outlook en la nube (Exchange Online), así que no tiene un calendario que se pueda usar. Conecta la cuenta de trabajo con licencia de Microsoft 365 o una cuenta de Outlook.com.'), 'asset', false, 'no_mailbox');
        }

        $connection = $this->save($workspaceId, $userId, $provider, $subject, $tokens);
        if ($purpose === 'calendar' && in_array($provider, [ConnectionProvider::Google, ConnectionProvider::Microsoft], true)) {
            $this->linkCalendar($connection, $provider, $subject, $outlook['teams'] ?? null);
        }
        if ($provider === ConnectionProvider::LinkedIn) {
            app(LinkedInLeads::class)->reattach($connection);
            // La página elegida vuelve a traer sus comentarios (0.66.0).
            LinkedInPageAccount::sync($connection);
        }
        $this->audit->handle('connection.connected', $connection, ['provider' => $provider->value, 'purpose' => $purpose, 'scopes' => $tokens->scopes], $workspaceId, null, $userId);

        return $connection;
    }

    public function save(string $workspaceId, string $userId, ConnectionProvider $provider, string $subject, TokenSet $tokens): OAuthConnection
    {
        $connection = OAuthConnection::query()->firstOrNew(['workspace_id' => $workspaceId, 'provider' => $provider->value, 'subject' => $subject]);
        // Con `include_granted_scopes` Google devuelve también lo concedido antes; Meta y TikTok, solo lo de ahora.
        $connection->fill([
            'status' => OAuthConnection::ACTIVE,
            'external_id' => $tokens->externalId,
            'account_name' => $tokens->accountName !== null ? mb_substr($tokens->accountName, 0, 190) : $connection->account_name,
            'scopes' => $tokens->scopes,
            'credentials' => array_filter(['access_token' => $tokens->accessToken, 'refresh_token' => $tokens->refreshToken ?? $connection->secret('refresh_token')]),
            'assets' => $this->assets($connection, $provider, $tokens),
            'expires_at' => $tokens->expiresAt,
            'refreshed_at' => now(),
            'checked_at' => now(),
            'last_error' => null,
            'connected_by' => $userId,
            'revoked_at' => null,
            // Reconectada: los avisos empiezan de cero (ConnectionAlerts).
            'alert_state' => null,
            'alert_sent_at' => null,
        ])->save();

        return $connection;
    }

    /**
     * Lo autorizado ahora sobre lo de antes. En LinkedIn, al volver a conectar se mantienen la cuenta y la página elegidas
     * si siguen entre las autorizadas.
     *
     * @return array<string, mixed>
     */
    private function assets(OAuthConnection $connection, ConnectionProvider $provider, TokenSet $tokens): array
    {
        $assets = array_replace($connection->assets ?? [], $tokens->assets);
        if ($provider === ConnectionProvider::LinkedIn && is_array($tokens->assets['linkedin'] ?? null)) {
            $assets['linkedin'] = LinkedInAssets::keepChoice($connection->asset('linkedin'), $tokens->assets['linkedin']);
        }

        return $assets;
    }

    /**
     * Agenda (M18): la persona `staff:{id}` usa esta conexión para su calendario de Google o de Microsoft (0.60.0).
     * Una persona tiene un solo calendario: si antes tenía el del otro proveedor, esa conexión se desconecta.
     *
     * `$teams`: si su calendario de Microsoft 365 puede crear reuniones de Teams (`OutlookCalendar::inspect`).
     *
     * 0.69.7: si cambió el calendario (otro proveedor u otra cuenta), las citas futuras olvidan el evento del
     * calendario anterior y se copian al nuevo.
     */
    private function linkCalendar(OAuthConnection $connection, ConnectionProvider $provider, string $subject, ?bool $teams): void
    {
        $id = str_starts_with($subject, 'staff:') ? substr($subject, 6) : '';
        $staff = PrefixedId::isUlid($id) ? BookingStaff::query()->find($id) : null;
        if ($staff === null) {
            throw new ConnectionError(__('No encontramos a esa persona de la agenda.'), 'asset');
        }
        $microsoft = $provider === ConnectionProvider::Microsoft;
        $before = (array) ($staff->calendar ?? []);
        $previous = (string) ($before['connection_id'] ?? '');
        if ($previous !== '' && $previous !== $connection->id) {
            $old = OAuthConnection::query()->whereKey($previous)->first();
            if ($old !== null && $old->status !== OAuthConnection::REVOKED) {
                app(DisconnectConnection::class)->handle($old);
            }
        }
        $staff->forceFill(['calendar' => array_filter([
            'provider' => $provider->value,
            'connection_id' => $connection->id,
            'calendar_id' => 'primary',
            'email' => $connection->account_name,
            'connected_at' => now()->toIso8601String(),
            'scopes' => array_values(array_intersect($connection->scopes ?? [], $microsoft ? MicrosoftProvider::scopes() : GoogleProvider::scopesFor('calendar'))),
            // Si su calendario de Microsoft 365 puede crear reuniones de Teams (las cuentas personales no siempre).
            'teams' => $microsoft ? $teams : null,
        ], fn ($v) => $v !== null)])->save();

        $changed = $before !== [] && (($before['provider'] ?? 'google') !== $provider->value || ($before['email'] ?? null) !== $connection->account_name);
        $this->resyncAppointments($staff, $changed);
    }

    /**
     * Las citas futuras de la persona van a su calendario recién conectado. Con `$forget` (cambió de calendario) dejan
     * el ID del evento del anterior, que en el nuevo no existe. Las reuniones ya enviadas al cliente no cambian.
     */
    private function resyncAppointments(BookingStaff $staff, bool $forget): void
    {
        $query = Appointment::query()->where('staff_id', $staff->id)->whereIn('status', Appointment::ACTIVE)
            ->where('starts_at', '>', now())->orderBy('starts_at')->limit(self::RESYNC_MAX);
        foreach ($query->get() as $appointment) {
            if ($forget && $appointment->external_calendar_event_id !== null) {
                $appointment->forceFill(['external_calendar_event_id' => null])->save();
            } elseif ($appointment->external_calendar_event_id !== null) {
                continue;
            }
            SyncAppointmentCalendar::dispatch($staff->workspace_id, $appointment->id)->afterCommit();
        }
    }
}
