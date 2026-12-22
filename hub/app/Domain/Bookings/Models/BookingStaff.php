<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Models;

use App\Domain\Connections\Models\OAuthConnection;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Persona que atiende citas (M18). `calendar` guarda cifrada la conexión con
 * Google Calendar: `{access_token, refresh_token, expires_at, calendar_id, email}`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $user_id
 * @property string $name
 * @property string|null $email
 * @property string $timezone
 * @property string|null $color color en el calendario del panel (#RRGGBB)
 * @property array<string, mixed>|null $calendar
 * @property bool $active
 */
class BookingStaff extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'sf';

    protected $table = 'booking_staff';

    protected $fillable = ['workspace_id', 'user_id', 'name', 'email', 'timezone', 'color', 'calendar', 'active'];

    protected $hidden = ['calendar', 'email'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'calendar' => EncryptedJson::class, 'active' => 'boolean'];
    }

    /** Con el token propio de antes (refresh_token) o con una conexión de Google del módulo común (connection_id). */
    public function calendarConnected(): bool
    {
        return is_array($this->calendar) && (($this->calendar['refresh_token'] ?? '') !== '' || ($this->calendar['connection_id'] ?? '') !== '');
    }

    /**
     * El estado real de su calendario (0.77.0): `ok`, `reconnect` si Google o Microsoft dejaron de aceptar el acceso (ni
     * se copian las citas ni se ve lo ocupado hasta volver a conectarlo) o null si no conectó ninguno.
     */
    public function calendarStatus(): ?string
    {
        if (! $this->calendarConnected()) {
            return null;
        }
        $id = (string) ($this->calendar['connection_id'] ?? '');
        if ($id === '') {
            return ($this->calendar['reconnect'] ?? false) === true ? 'reconnect' : 'ok';
        }
        $status = OAuthConnection::withoutWorkspaceScope()->where('workspace_id', $this->workspace_id)->whereKey($id)->value('status');

        return $status === null || $status === OAuthConnection::ACTIVE ? 'ok' : 'reconnect';
    }

    /** `google` o `microsoft` (0.60.0); las conexiones de antes no guardaban el proveedor y son de Google. */
    public function calendarProvider(): ?string
    {
        if (! $this->calendarConnected()) {
            return null;
        }

        return ($this->calendar['provider'] ?? null) === 'microsoft' ? 'microsoft' : 'google';
    }
}
