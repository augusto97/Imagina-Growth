<?php

declare(strict_types=1);

namespace App\Domain\Sites\Alerts;

use App\Domain\Agency\Alerts\AgencyAlerts;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Sites\Addresses\MoveEvidence;
use App\Domain\Sites\Addresses\StoreAddress;
use App\Domain\Sites\Mail\SiteAlertMail;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Sites\Web\WebGuide;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Los avisos de una tienda o un sitio conectado (0.84.0): en la app y por correo a dueños y administradores, como los de las
 * demás conexiones (`ConnectionAlerts`). Cada uno sale una vez por cambio.
 *
 * - **Otra dirección** (`address`): llegaron datos con las claves de la tienda desde otra dirección y hay que decir qué es.
 * - **Se mudó** (`moved`): se sabe que la tienda está en la dirección nueva y ya se sigue ahí; se cuenta por qué y cómo
 *   devolverlo. **Volvió** (`returned`): la de antes envió otra vez, así que se deshizo.
 * - **Dejó de enviar datos** (`silent`): un día entero sin nada; y otra vez cuando vuelve (`back`). Una tienda que ya llevaba
 *   más de dos días callada no avisa: no es una novedad.
 * - **No nos deja crear cupones** (`coupons`): tres seguidos sin poder crearlos (`CouponTrouble`).
 * - **Se acabaron los cupones de hoy** (`coupon_cap`): un formulario llegó a su tope del día. Los demás se siguen creando.
 * - **Ya no tiene el código** (`line_gone`, 0.95.0): una web sin el plugin donde el chat, el botón de WhatsApp o un formulario estaban
 *   funcionando; y otra vez cuando vuelve (`line_back`). Si ahí no funcionaba nada, se ve en la pantalla y no se avisa.
 *
 * Que dejó de enviar datos o perdió el código, y que volvió, también lo sabe la agencia del negocio (0.87.0, `AgencyAlerts`).
 */
class SiteAlerts
{
    public const ADDRESS = 'address';

    public const MOVED = 'moved';

    public const RETURNED = 'returned';

    public const SILENT = 'silent';

    public const BACK = 'back';

    public const COUPONS = 'coupons';

    public const COUPON_CAP = 'coupon_cap';

    public const LINE_GONE = 'line_gone';

    public const LINE_BACK = 'line_back';

    /** Pasadas estas horas sin datos ya no es una novedad. */
    private const SILENT_NEWS_HOURS = 48;

    public function __construct(private readonly Branding $branding, private readonly AgencyAlerts $agency) {}

    public function address(Workspace $workspace, Site $site, SiteAddress $address): void
    {
        $this->send($workspace, $site, self::ADDRESS, __('Llegan datos de :site desde otra dirección: :address', ['site' => $site->host, 'address' => $address->address]),
            __('Los guardamos aparte para no mezclarlos. Dinos si es una copia de prueba o si cambiaste de dirección.'),
            $address->publicId().':'.$address->first_seen_at->getTimestamp(), ['address' => $address->address, 'former' => $address->former_at !== null, 'alone' => MoveEvidence::eligible($address)]);
    }

    /** @param  string  $from  la dirección de antes; `$reason`, por qué se sabe (`MoveEvidence`) */
    public function moved(Workspace $workspace, Site $site, string $from, string $reason): void
    {
        $to = StoreAddress::parse($site->url)?->label() ?? $site->host;
        $this->send($workspace, $site, self::MOVED, __('Tu sitio ahora está en :address', ['address' => $to]),
            self::movedReason($reason, $from).' '.__('Seguimos en la dirección nueva, con toda tu historia. Si era una copia de prueba, dilo aquí y lo devolvemos.'),
            $site->publicId().':'.now()->getTimestamp(), ['address' => $to, 'from' => $from, 'why' => self::movedReason($reason, $from)]);
    }

    public function returned(Workspace $workspace, Site $site, SiteAddress $address): void
    {
        $this->send($workspace, $site, self::RETURNED, __('Tu sitio sigue en :site', ['site' => $site->host]),
            __('Volvió a enviar datos, así que deshicimos el cambio a :address. Dinos qué es esa otra dirección.', ['address' => $address->address]),
            $address->publicId().':'.now()->getTimestamp(), ['address' => $address->address]);
    }

    public static function movedReason(string $reason, string $from): string
    {
        return match ($reason) {
            MoveEvidence::REDIRECT => __('Quien abre :from llega a la dirección nueva.', ['from' => $from]),
            MoveEvidence::VISITS => __('En :from ya no hay visitas y los datos llegan de la nueva.', ['from' => $from]),
            default => __('Desde :from no llegaba nada hacía un día y desde la nueva sí.', ['from' => $from]),
        };
    }

    /**
     * Lo que vio la revisión de cada diez minutos: avisa lo nuevo y lo que ya se arregló, una vez cada cosa.
     *
     * @param  list<array{key: string, severity: string, params: array<string, int|string>}>  $causes  las de `SiteHealth`
     * @param  bool  $settling  el hub acaba de volver de una caída: que una tienda no haya enviado no es cosa suya
     */
    public function review(Workspace $workspace, Site $site, array $causes, bool $settling = false): void
    {
        $by = array_column($causes, 'params', 'key');
        $this->line($workspace, $site, isset($by['line_gone']), $settling);
        $silentAt = ($site->alerts ?? [])[self::SILENT]['at'] ?? null;
        if (isset($by['server_silent'])) {
            $hours = (int) ($by['server_silent']['hours'] ?? 0);
            if ($silentAt === null && $hours < self::SILENT_NEWS_HOURS && ! $settling) {
                SiteAlertState::change($site, self::SILENT, fn (): array => ['at' => now()->toIso8601String()]);
                $this->send($workspace, $site, self::SILENT, __(':site dejó de enviar datos', ['site' => $site->host]),
                    __('Hace :hours horas que no recibimos pedidos, clientes ni formularios. Revisa que el sitio abra y que el plugin siga activo.', ['hours' => $hours]),
                    $site->publicId().':'.now()->getTimestamp(), ['hours' => $hours]);
            }
        } elseif ($silentAt !== null && ! isset($by['server_late'], $by['address_instead'])) {
            SiteAlertState::change($site, self::SILENT, fn (): ?array => null);
            $this->send($workspace, $site, self::BACK, __(':site volvió a enviar datos', ['site' => $site->host]), __('Ya estamos recibiendo sus datos otra vez. No tienes que hacer nada.'),
                $site->publicId().':'.now()->getTimestamp());
        }

        $coupons = CouponTrouble::of($site);
        if ($coupons !== null && ! $coupons['alerted']) {
            CouponTrouble::alerted($site);
            $this->send($workspace, $site, self::COUPONS, __(':site no nos deja crear cupones', ['site' => $site->host]), self::couponReason($coupons['reason']),
                $site->publicId().':'.$coupons['since'], $coupons);
        }
    }

    /** Una web sin el plugin perdió el código o ya lo tiene otra vez (0.95.0). `told`: si se avisó, para contar también que volvió. */
    private function line(Workspace $workspace, Site $site, bool $gone, bool $settling): void
    {
        $known = ($site->alerts ?? [])[self::LINE_GONE] ?? null;
        if ($gone && $known === null && ! $settling) {
            $told = self::inUse($site);
            SiteAlertState::change($site, self::LINE_GONE, fn (): array => ['at' => now()->toIso8601String(), 'told' => $told]);
            if ($told) {
                $this->send($workspace, $site, self::LINE_GONE, __(':site ya no tiene el código', ['site' => $site->host]),
                    __('Ahí ya no aparecen el chat ni tus formularios.').' '.WebGuide::gone($site->platform), $site->publicId().':'.now()->getTimestamp(), ['why' => WebGuide::gone($site->platform)]);
            }
        } elseif (! $gone && $known !== null) {
            SiteAlertState::change($site, self::LINE_GONE, fn (): ?array => null);
            if ($known['told'] ?? false) {
                $this->send($workspace, $site, self::LINE_BACK, __(':site ya tiene el código otra vez', ['site' => $site->host]), __('El chat y tus formularios vuelven a aparecer. No tienes que hacer nada.'),
                    $site->publicId().':'.now()->getTimestamp());
            }
        }
    }

    /** ¿Había algo encendido que la gente viera en esa web? */
    private static function inUse(Site $site): bool
    {
        return OnsiteWidget::query()->where('status', 'active')->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $site->id))->whereNotIn('kind', OnsiteWidget::CONVERSION_KINDS)->get()
            ->contains(fn (OnsiteWidget $widget): bool => $widget->isLive());
    }

    /** Un formulario llegó a su tope de cupones del día: se avisa una vez al día. */
    public function couponCap(Workspace $workspace, Site $site, string $widget, string $widgetPublicId, int $cap): void
    {
        $this->send($workspace, $site, self::COUPON_CAP, __('«:widget» ya repartió :cap cupones hoy', ['widget' => $widget, 'cap' => $cap]),
            __('Es el tope de un día. Los siguientes se crean más despacio y les llegan a las personas por el canal que dejaron.'),
            $widgetPublicId.':'.now()->toDateString(), ['widget' => $widget, 'cap' => $cap], 'en-el-sitio/'.$widgetPublicId);
    }

    public static function couponReason(string $reason): string
    {
        return match ($reason) {
            'blocked' => __('Un firewall o un plugin de seguridad bloqueó nuestras peticiones.'),
            'rejected' => __('La tienda rechazó el cupón. Revisa que WooCommerce esté activo y que acepte cupones.'),
            'error' => __('La tienda respondió con un error.'),
            default => __('La tienda no respondió a tiempo.'),
        };
    }

    /** @param  array<string, mixed>  $data  lo que muestra el correo además del sitio */
    protected function send(Workspace $workspace, Site $site, string $state, string $title, string $body, string $ref, array $data = [], ?string $path = null): void
    {
        $path ??= 'sitios/'.$site->publicId();
        DeliverTeamNotice::for($workspace, new TeamNotice(kind: 'connection.alert', group: 'connections', title: $title, body: $body, path: $path, dedupe: 'site:'.$state.':'.$ref));

        $brand = $this->branding->for($workspace);
        $url = rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId().'/'.$path;
        // A la gente de su agencia, lo que se cae y lo que vuelve le llega junto con lo de sus otros clientes (0.87.0).
        $grouped = $this->agency->record($workspace, $state, $site->publicId(), (string) $site->host, null, $body, $path);
        $recipients = $workspace->users()->wherePivotIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])->whereNotIn('users.id', $grouped)->pluck('email')
            ->map(fn ($e) => (string) $e)->filter(fn (string $e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false)->unique()->take(10);
        foreach ($recipients as $to) {
            try {
                Mail::to($to)->send(new SiteAlertMail($workspace->name, $state, (string) $site->host, $title, $data, $brand, $url));
            } catch (Throwable $e) {
                Log::warning('igr.sites.alert_failed', ['workspace' => $workspace->id, 'site' => $site->id, 'state' => $state, 'error' => class_basename($e)]);
            }
        }
        Log::info('igr.sites.alert', ['workspace' => $workspace->id, 'site' => $site->id, 'state' => $state, 'recipients' => $recipients->count(), 'agency' => count($grouped)]);
    }
}
