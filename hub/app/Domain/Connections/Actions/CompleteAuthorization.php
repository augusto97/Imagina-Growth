<?php

declare(strict_types=1);

namespace App\Domain\Connections\Actions;

use App\Domain\Bookings\Calendars\CalendarSwitch;
use App\Domain\Bookings\Microsoft\OutlookCalendar;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Capture\LeadAds\LinkedInLeads;
use App\Domain\Connections\Assets\LinkedInAssets;
use App\Domain\Connections\Data\TokenSet;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Jobs\RenewMetaPages;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\GoogleProvider;
use App\Domain\Connections\Providers\MicrosoftProvider;
use App\Domain\Connections\Providers\ProviderRegistry;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Messaging\Comments\Support\LinkedInPageAccount;
use App\Domain\Sheets\Exports\ExportAccounts;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Ids\PrefixedId;

/**
 * Canjea el código de la vuelta y guarda la conexión (una por espacio de trabajo, proveedor y sujeto: volver a
 * conectar reemplaza los tokens). Los tokens quedan cifrados; a la auditoría solo van el proveedor y los alcances.
 * Debe correr con el espacio de trabajo activo (CurrentWorkspace::run).
 */
final class CompleteAuthorization
{
    /** Alcances sin los que la conexión no sirve para nada, por uso. */
    private const REQUIRED = [
        'google:measurement' => ['https://www.googleapis.com/auth/datamanager', 'https://www.googleapis.com/auth/adwords', 'https://www.googleapis.com/auth/analytics.edit'],
        'google:calendar' => ['https://www.googleapis.com/auth/calendar.events'],
        'google:sheets' => [SheetsConnection::SCOPE],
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
            // 0.81.0: el mensaje nombra las casillas que faltan; `detail` abre el mismo problema en la guía.
            throw match ($provider->value.':'.$purpose) {
                'google:measurement' => new ConnectionError(__('Google no dio ningún permiso para medir tus anuncios. Vuelve a conectar y marca las casillas de Google Ads (ver y administrar tus cuentas), de los datos de clientes y de Google Analytics.'), 'scopes', false, 'ads_scopes'),
                'google:calendar' => self::calendarScopes(),
                'google:sheets' => new ConnectionError(__('Google no dio el permiso para usar tus hojas. Vuelve a conectar y deja marcada la casilla de Google Drive.'), 'scopes', false, 'sheets_scopes'),
                'microsoft:calendar' => new ConnectionError(__('Microsoft no dio el permiso de ver y editar tu calendario (Calendars.ReadWrite). Vuelve a conectar y acepta todos los permisos.'), 'scopes'),
                default => new ConnectionError(__('No aceptaste los permisos que hacen falta. Vuelve a conectar y marca todas las casillas.'), 'scopes'),
            };
        }
        $all = self::REQUIRED_ALL[$provider->value.':'.$purpose] ?? [];
        if (array_diff($all, $tokens->scopes) !== []) {
            throw self::calendarScopes();
        }

        // Una cuenta de Microsoft sin buzón en la nube no tiene calendario: se dice antes de guardar nada (0.69.7).
        $outlook = $purpose === 'calendar' && $provider === ConnectionProvider::Microsoft ? app(OutlookCalendar::class)->inspect($tokens->accessToken) : null;
        if ($outlook !== null && $outlook['mailbox'] === false) {
            throw new ConnectionError(__('Esa cuenta de Microsoft no tiene un buzón de Outlook en la nube (Exchange Online), así que no tiene un calendario que se pueda usar. Conecta la cuenta de trabajo con licencia de Microsoft 365 o una cuenta de Outlook.com.'), 'asset', false, 'no_mailbox');
        }

        $staff = $purpose === 'calendar' && in_array($provider, [ConnectionProvider::Google, ConnectionProvider::Microsoft], true) ? $this->staff($subject) : null;
        if ($staff !== null && $this->changesCalendar($staff, $provider, $subject, $tokens)) {
            // Antes de guardar: si es otra cuenta del mismo proveedor, su acceso reemplaza al anterior (0.77.0).
            app(CalendarSwitch::class)->leave($staff);
        }
        $connection = $this->save($workspaceId, $userId, $provider, $subject, $tokens);
        if ($staff !== null) {
            $this->linkCalendar($connection, $provider, $staff, $outlook['teams'] ?? null);
        }
        if ($provider === ConnectionProvider::LinkedIn) {
            app(LinkedInLeads::class)->reattach($connection);
            // La página elegida vuelve a traer sus comentarios (0.66.0).
            LinkedInPageAccount::sync($connection);
        }
        if ($provider === ConnectionProvider::Meta) {
            // Las páginas, cuentas de Instagram y formularios que ya usaban esta conexión toman su token nuevo (0.77.0).
            RenewMetaPages::dispatch($workspaceId, $connection->id)->afterCommit();
        }
        if ($subject === SheetsConnection::SUBJECT) {
            ExportAccounts::arrived($workspaceId);   // lo que se guardaba en una hoja sigue donde iba (0.90.0)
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
            'connected_at' => now(),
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
     * Las citas futuras quedan al día en el calendario conectado (`CalendarSwitch`, 0.77.0).
     */
    private function linkCalendar(OAuthConnection $connection, ConnectionProvider $provider, BookingStaff $staff, ?bool $teams): void
    {
        $microsoft = $provider === ConnectionProvider::Microsoft;
        $previous = (string) ($staff->calendar['connection_id'] ?? '');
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

        app(CalendarSwitch::class)->arrive($staff);
    }

    private static function calendarScopes(): ConnectionError
    {
        return new ConnectionError(__('Google necesita los dos permisos del calendario: ver tu disponibilidad y crear los eventos de las citas. Vuelve a conectar y marca las dos casillas.'), 'scopes', false, 'calendar_scopes');
    }

    /** La persona de la agenda del sujeto `staff:{id}`. */
    private function staff(string $subject): BookingStaff
    {
        $id = str_starts_with($subject, 'staff:') ? substr($subject, 6) : '';

        return (PrefixedId::isUlid($id) ? BookingStaff::query()->find($id) : null)
            ?? throw new ConnectionError(__('No encontramos a esa persona de la agenda.'), 'asset');
    }

    /**
     * ¿Conecta un calendario distinto del que tenía: el de otro proveedor u otra cuenta? Sin saber cuál era la cuenta (las
     * conexiones de antes no la guardaban) se trata como la misma: cada cita busca su evento y, si no está, se crea.
     */
    private function changesCalendar(BookingStaff $staff, ConnectionProvider $provider, string $subject, TokenSet $tokens): bool
    {
        if ($staff->calendarConnected() && $staff->calendarProvider() !== $provider->value) {
            return true;
        }
        $last = OAuthConnection::query()->where('provider', $provider->value)->where('subject', $subject)->first();
        if ($last === null) {
            return false;
        }

        return $last->external_id !== null && $tokens->externalId !== null
            ? $last->external_id !== $tokens->externalId
            : $last->account_name !== null && $tokens->accountName !== null && $last->account_name !== $tokens->accountName;
    }
}
