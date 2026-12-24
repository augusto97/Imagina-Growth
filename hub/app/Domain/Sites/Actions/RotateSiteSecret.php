<?php

declare(strict_types=1);

namespace App\Domain\Sites\Actions;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\RotationInProgress;
use App\Domain\Sites\Support\SecretBox;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Domain\Sites\Support\SiteKeys;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\Cache;

/**
 * Rota el secreto: envía el nuevo al sitio firmado con el actual y, si el
 * sitio lo acepta, guarda el anterior durante 24 h (api-connector.md §2 y §6).
 * El secreto nuevo solo viaja por HTTPS (`SendSiteCommand`, 0.42.0).
 *
 * 0.67.0 (auditoría de seguridad G3):
 * - Al plugin 0.1.23 o posterior el secreto nuevo va cifrado con el que firma (`secret_box`, `SecretBox`); a uno
 *   anterior, en `secret` como siempre.
 * - No se encadena otra rotación mientras la anterior está en curso (el anterior todavía vale): el plugin 0.1.23 también
 *   la rechaza, para que quien tenga un secreto filtrado no saque al hub con dos rotaciones seguidas.
 * - El secreto nuevo se guarda (`pending_secret`) antes de enviarlo. Si no se supo la respuesta (el sitio no contestó o
 *   falló con 5xx), el hub acepta también ese secreto en lo que firma el sitio y el reintento manda el mismo: el plugin
 *   acepta repetir la misma rotación. Si el sitio la rechazó (4xx), no cambió nada y se olvida.
 */
final class RotateSiteSecret
{
    public function __construct(private SendSiteCommand $command, private RecordAuditLog $audit) {}

    public function handle(Site $site): Site
    {
        $lock = Cache::lock('igr-site-rotate:'.$site->id, 60);
        if (! $lock->get()) {
            throw new RotationInProgress(__('Ya se está cambiando la clave de este sitio. Espera un momento.'));
        }
        try {
            return $this->rotate($site);
        } finally {
            $lock->release();
        }
    }

    private function rotate(Site $site): Site
    {
        $old = $site->secret;
        if ($old === null || ! $site->can(SiteCapabilities::COMMANDS)) {
            throw SiteCommandRejected::noPlugin($site);
        }
        $pending = $site->pending_secret;
        if ($pending === null && $site->previous_secret !== null && $site->previous_secret_expires_at?->isFuture()) {
            throw new RotationInProgress(__('La clave de este sitio se cambió hace menos de 24 horas y la anterior todavía vale. Podrás cambiarla otra vez cuando pasen. Si crees que se filtró, desconecta el sitio y vuelve a conectarlo.'));
        }
        $new = $pending ?? SiteKeys::secret();
        if ($pending === null) {
            $site->forceFill(['pending_secret' => $new, 'pending_secret_at' => now()])->save();
        }

        try {
            $this->send($site, $new, $old);
        } catch (SiteCommandRejected $e) {
            if ($pending !== null && $e->httpStatus === 401) {
                // El sitio aplicó la rotación hace más de 24 h y ya no acepta el anterior: se repite firmada con la nueva.
                $this->send($site, $new, $new);
            } else {
                if ($e->httpStatus < 500) {
                    $site->forceFill(['pending_secret' => null, 'pending_secret_at' => null])->save();
                }
                throw $e;
            }
        }

        $site->forceFill([
            'secret' => $new,
            'previous_secret' => $old,
            'previous_secret_expires_at' => now()->addHours((int) config('igr.signature.previous_secret_grace_hours')),
            'secret_rotated_at' => now(),
            'pending_secret' => null,
            'pending_secret_at' => null,
        ])->save();

        $this->audit->handle('site.secret_rotated', $site, [], $site->workspace_id);

        return $site;
    }

    private function send(Site $site, string $new, string $signWith): void
    {
        $args = PluginRelease::older($site->getAttribute('plugin_version'), PluginRelease::SECRET_BOX)
            ? ['secret' => $new]
            : ['secret_box' => SecretBox::seal($new, $signWith)];
        $this->command->handle($site, 'secret.rotate', $args, signWith: $signWith);
    }
}
