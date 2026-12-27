<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * El enlace con los pasos para quien maneja la web (0.95.0, docs/diseno/en-cualquier-web.md §2.2): sin cuenta, por 30 días y con la marca de la agencia
 * si la tiene. La clave es una firma de la app: no se guarda, no se adivina y no sirve en otra web. Anularlo cambia lo que se firma, así que el que ya
 * se mandó deja de abrir. `/instalar/` no se escribe en los registros del servidor (`infra/caddy/Caddyfile`).
 */
final class InstallLink
{
    public const DAYS = 30;

    public const PATTERN = '[0-9a-f]{48}';

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** El de esa web, por otros 30 días. Si ya había uno sigue siendo el mismo: puede que alguien lo tenga abierto. */
    public function create(Site $site, ?string $userId): WebInstall
    {
        $install = WebInstall::for($site);
        $fresh = ! self::alive($install);
        $install->forceFill(['link_nonce' => $fresh ? Str::random(32) : $install->link_nonce, 'link_expires_at' => now()->addDays(self::DAYS), 'link_created_by' => $userId])->save();
        if ($fresh) {
            $this->audit->handle('site.web_link_created', $site, ['host' => $site->host], $site->workspace_id, null, $userId);
        }

        return $install;
    }

    public function revoke(Site $site, ?string $userId): void
    {
        $install = WebInstall::for($site);
        if ($install->link_nonce === null) {
            return;
        }
        $install->forceFill(['link_nonce' => null, 'link_expires_at' => null, 'link_created_by' => null])->save();
        $this->audit->handle('site.web_link_revoked', $site, ['host' => $site->host], $site->workspace_id, null, $userId);
    }

    /** @return array{url: string, expires_at: string}|null para el panel; null si no hay o ya venció */
    public static function view(Site $site, WebInstall $install): ?array
    {
        return ! self::alive($install) ? null : [
            'url' => BookingSettings::origin(Workspace::query()->findOrFail($site->workspace_id)).'/p/'.$site->public_key.'/instalar/'.self::token($site, (string) $install->link_nonce),
            'expires_at' => (string) $install->link_expires_at?->toIso8601String(),
        ];
    }

    /** ¿Es la clave de esta web? Null si no existe, se cambió a mano o se anuló; `expires_at` dice si todavía sirve. */
    public static function find(Site $site, string $token): ?WebInstall
    {
        $install = WebInstall::query()->where('site_id', $site->id)->first();

        return $install !== null && $install->link_nonce !== null && hash_equals(self::token($site, $install->link_nonce), $token) ? $install : null;
    }

    public static function alive(WebInstall $install): bool
    {
        return $install->link_nonce !== null && $install->link_expires_at?->isFuture() === true;
    }

    private static function token(Site $site, string $nonce): string
    {
        return substr(hash_hmac('sha256', 'igr-web-install|'.$site->workspace_id.'|'.$site->id.'|'.$nonce, (string) config('app.key')), 0, 48);
    }
}
