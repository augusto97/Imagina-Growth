<?php

declare(strict_types=1);

namespace App\Domain\Connections\Actions;

use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Capture\LeadAds\LinkedInLeads;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\ProviderRegistry;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Messaging\Channels\Drivers\LinkedInPageDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Sheets\Exports\ExportAccounts;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Desconecta: revoca el acceso en el proveedor (lo mejor posible), borra los tokens y suelta lo que dependía de la
 * conexión. Los destinos de anuncios vuelven a sus tokens pegados a mano si los tienen; si no, quedan en pausa con
 * el aviso. Las cuentas de WhatsApp, Messenger e Instagram conectadas así quedan desconectadas, las personas de
 * la agenda sin calendario, las cuentas de leads de LinkedIn en espera de la reconexión y las hojas de Google sin escribirse. Corre con el
 * espacio de trabajo activo.
 */
final class DisconnectConnection
{
    public function __construct(private readonly ProviderRegistry $providers, private readonly RecordAuditLog $audit) {}

    /**
     * @param  bool  $byPerson  alguien la desconectó en Conexiones (0.71.1): sus canales quedan como quitados (`removed_at`) y
     *                          la bandeja no avisa que se desconectaron; si no (el proveedor la revocó, un token vencido), sí.
     */
    public function handle(OAuthConnection $connection, bool $revokeRemote = true, bool $byPerson = false): void
    {
        $notice = __('Se desconectó la cuenta de :provider. Vuelve a conectarla en Conexiones o pega los datos a mano.', ['provider' => $connection->provider->label()]);
        if ($connection->provider === ConnectionProvider::LinkedIn) {
            // Antes de borrar los tokens: las cuentas de leads sueltan su webhook y esperan la reconexión.
            app(LinkedInLeads::class)->detach($connection, __('Se desconectó LinkedIn. Vuelve a conectarlo en Conexiones para seguir recibiendo los leads.'));
        }
        if ($revokeRemote && $connection->secret('access_token') !== null && ! $this->sharedGrant($connection)) {
            try {
                $this->providers->for($connection->provider)->revoke($connection);
            } catch (ConnectionError $e) {
                // Sin red o con el token ya revocado: se borra igual en el hub.
                Log::notice('igr.connections.revoke_failed', ['connection' => $connection->publicId(), 'reason' => $e->reason]);
            }
        }

        DB::transaction(function () use ($connection, $notice, $byPerson): void {
            $connection->forceFill(['status' => OAuthConnection::REVOKED, 'credentials' => null, 'revoked_at' => now(), 'expires_at' => null])->save();

            foreach (AdDestination::query()->where('oauth_connection_id', $connection->id)->get() as $destination) {
                $destination->oauth_connection_id = null;
                $destination->forgetLinkedConnection();
                $manual = match ($destination->platform) {
                    Platform::Google => $destination->hasGoogleAuth() || $destination->credential('api_secret') !== null,
                    default => $destination->credential('access_token') !== null,
                };
                if (! $manual) {
                    $destination->status = 'paused';
                    $destination->last_error = $notice;
                }
                $destination->save();
            }

            foreach (ChannelAccount::query()->where('oauth_connection_id', $connection->id)->get() as $account) {
                // La página de LinkedIn (0.66.0) guarda además los ajustes de la IA en los comentarios para cuando vuelva.
                // Las de Meta, sus ajustes y sus identificadores (0.77.0): al reconectar vuelve la misma cuenta.
                $keep = $account->provider === LinkedInPageDriver::PROVIDER ? array_intersect_key($account->config ?? [], ['comment_ai' => true]) : $account->configToKeep();
                $account->forceFill(['oauth_connection_id' => null, 'status' => 'disconnected', 'is_default' => false, 'config' => $keep, 'last_error' => mb_substr($notice, 0, 500),
                    'removed_at' => $byPerson ? now() : null])->save();
            }

            foreach (BookingStaff::query()->whereNotNull('calendar')->get() as $staff) {
                if (($staff->calendar['connection_id'] ?? null) === $connection->id) {
                    $staff->forceFill(['calendar' => null])->save();
                }
            }

            if ($connection->subject === SheetsConnection::SUBJECT) {
                ExportAccounts::left($connection->workspace_id);   // las hojas dejan de escribirse (0.90.0)
            }
        });

        $this->audit->handle('connection.disconnected', $connection, ['provider' => $connection->provider->value], $connection->workspace_id);
    }

    /**
     * ¿Otra conexión activa usa el mismo permiso en el proveedor? Revocar en Google quita el acceso de esa cuenta a todo
     * el proyecto (https://developers.google.com/identity/protocols/oauth2/web-server#tokenrevoke), y en Meta el permiso es
     * del mismo usuario del sistema o de la misma WABA: si una agencia conectó la misma cuenta en dos espacios de
     * trabajo (o la misma persona conectó su calendario), revocar aquí rompería la otra. Solo se borra en el hub.
     */
    private function sharedGrant(OAuthConnection $connection): bool
    {
        $others = OAuthConnection::withoutWorkspaceScope()->where('provider', $connection->provider->value)
            ->where('status', OAuthConnection::ACTIVE)->whereKeyNot($connection->id);

        return match (true) {
            str_starts_with($connection->subject, 'waba:') => $others->where('subject', $connection->subject)->exists(),
            $connection->external_id !== null && $connection->external_id !== '' => $others->where('external_id', $connection->external_id)->exists(),
            default => false,
        };
    }
}
