<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Models;

use App\Support\Ids\HasPrefixedUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un inicio de sesión de una persona en el panel (0.34.0, A14, modulos.md M01). No es de un espacio de trabajo: es de
 * la persona. Nunca guarda la IP completa: `ip_hint` (los dos primeros bloques) y `ip_hash` (HMAC). Lo escribe y lo lee
 * `Support\UserSessions`.
 *
 * @property string $id
 * @property string $user_id
 * @property string $device_type desktop | mobile | tablet | ''
 * @property string $os
 * @property string $browser
 * @property string|null $ip_hint
 * @property string|null $ip_hash
 * @property Carbon $created_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $revoked_at
 */
class UserSession extends Model
{
    use HasPrefixedUlid;

    public const ID_PREFIX = 'uss';

    public $timestamps = false;

    protected $fillable = ['user_id', 'device_type', 'os', 'browser', 'ip_hint', 'ip_hash', 'created_at', 'last_seen_at', 'revoked_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** «Chrome en Windows», para el registro de actividad (la SPA lo arma con sus textos). */
    public function label(): string
    {
        return (string) __(':browser en :os', [
            'browser' => $this->browser !== '' ? $this->browser : __('Un navegador'),
            'os' => $this->os !== '' ? $this->os : __('un equipo'),
        ]);
    }
}
