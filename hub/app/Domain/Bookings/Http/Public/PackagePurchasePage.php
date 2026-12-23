<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Access\BookingAccessLinks;
use App\Domain\Bookings\Access\BookingVisitor;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackageNotifier;
use App\Domain\Bookings\Packages\PackagePageLink;
use App\Domain\Bookings\Packages\PackagePresenter;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Payments\Actions\CheckPaymentLink;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * La página de una compra (0.83.0, docs/diseno/paquetes-sesiones.md §3.1): el botón de pagar y, al volver de la pasarela, si ya entró el
 * pago. Se actualiza sola y, si el aviso de la pasarela se demora, le pregunta. Corre con el espacio de trabajo activo.
 *
 * **Nunca muestra el enlace personal por tener esta dirección:** la tienen la pasarela y quien pague, y los datos los pudo escribir otra
 * persona. «Agendar la primera» sale solo en el navegador que empezó la compra desde ese enlace personal (una galleta cifrada, solo
 * para esta página). A los demás les dice por dónde se lo mandamos, si de verdad salió y por un dato que escribieron.
 */
final class PackagePurchasePage
{
    private const COOKIE = 'igr_paquete';

    /** Lo que dura la galleta: más que el enlace de pago. */
    private const COOKIE_DAYS = 7;

    /** Segundos que se espera el mensaje de una compra que acaba de quedar lista. */
    private const SETTLING = 20;

    public function __construct(
        private readonly PublicBooking $public,
        private readonly BookingPageParts $parts,
        private readonly PackageCards $cards,
        private readonly BookingAccessLinks $links,
        private readonly CheckPaymentLink $check,
    ) {}

    public function show(Request $request, Workspace $ws, string $key, PackagePurchase $p): Response
    {
        $link = self::link($p);
        $back = BookingHoldPage::isBack($request);
        if ($back) {
            $this->ask($ws, $p, $link); // también sin JavaScript
        }
        $state = self::state($p, $link);
        $settings = BookingSettings::for($ws);
        $visitor = $state === 'active' ? $this->visitor($request, $ws, $p) : null;
        $page = PackagePageLink::token($p);
        $until = $link?->expires_at !== null ? CarbonImmutable::instance($link->expires_at) : null;
        $privacy = $ws->getAttribute('privacy_policy_url');
        // Vencida o devuelta, puede comprarlo otra vez si todavía se vende aquí.
        $package = in_array($state, ['expired', 'refunded'], true) && $settings['enabled'] && $this->public->bookable($ws)
            ? $this->cards->find($ws, BookingPackage::ID_PREFIX.'_'.$p->package_id) : null;

        return $this->public->view('bookings.purchase', $ws, $this->parts->brand($ws, $key) + [
            'state' => $state,
            'package' => $this->cards->bought($ws, $p),
            'amount' => BookingPageParts::money((string) ($link->paid_amount ?? $p->price), $p->currency),
            'provider' => $link !== null ? PaymentTexts::provider($link->provider) : null,
            'payUrl' => $state === 'pending' ? $link?->url : null,
            'until' => $until !== null ? PublicBooking::day($until, $ws->timezone ?: 'America/Bogota') : null,
            'back' => $back,
            'expires' => PackageTexts::expires($ws, $p),
            'bookUrl' => $visitor !== null ? BookingPageParts::base($key).$visitor->path(self::onlyService($p)) : null,
            'sent' => $state === 'active' && $visitor === null ? self::sent($ws, $p, $page) : null,
            'again' => $package !== null ? PackageCards::buyUrl($key, BookingVisitor::anyone(), $package) : null,
            'policy' => $settings['policy'],
            'privacyUrl' => is_string($privacy) && str_starts_with($privacy, 'https://') ? $privacy : null,
            'whatsappUrl' => BookingTicket::whatsappUrl($ws, $state === 'active' ? __('Hola, compré «:package» y quiero agendar la primera.', ['package' => $p->name])
                : __('Hola, quiero comprar «:package».', ['package' => $p->name])),
            'base' => BookingPageParts::base($key).'/cita/paquete/'.$page,
        ] + ($state === 'active' && $visitor === null ? BookingEntry::ask($key) : ['askUrl' => null]));
    }

    /** Lo que pregunta la página cada 5 segundos; al volver de pagar, también le pregunta a la pasarela. */
    public function status(Request $request, Workspace $ws, PackagePurchase $p): string
    {
        $link = self::link($p);
        if ($request->query('volvio') === '1') {
            $this->ask($ws, $p, $link);
        }

        return self::state($p, $link);
    }

    /** Recuerda en ese navegador que entró con su enlace personal. Cifrada, sin acceso desde JavaScript y solo para esta página. */
    public static function cookie(Request $request, string $key, PackagePurchase $p, string $token): Cookie
    {
        return new Cookie(self::COOKIE, Crypt::encryptString($p->id.'|'.$token), now()->addDays(self::COOKIE_DAYS), '/p/'.$key.'/cita/paquete', secure: $request->isSecure(), httpOnly: true, sameSite: Cookie::SAMESITE_LAX);
    }

    /**
     * Si el pago todavía no aparece, se le pregunta a la pasarela (cada 20 segundos como mucho): lo que diga la dirección no cuenta.
     */
    private function ask(Workspace $ws, PackagePurchase $p, ?PaymentLink $link): void
    {
        if ($link === null || $p->status !== 'pending' || ! in_array($link->status, ['pending', 'expired'], true) || ! Cache::add('igr-package-check:'.$ws->id.':'.$link->id, 1, 20)) {
            return;
        }
        try {
            $this->check->handle($link);
        } catch (PaymentGatewayException) {
            // La pasarela no responde: queda la tarea que revisa los enlaces.
        }
        $link->refresh();
        $p->refresh();
    }

    /**
     * `paid`: entró el pago y el paquete se está activando (va en la cola), o acaba de quedar listo y su mensaje todavía va saliendo: así
     * la página que queda ya puede decir por dónde se lo mandamos.
     *
     * @return 'pending'|'processing'|'paid'|'active'|'refunded'|'expired'
     */
    private static function state(PackagePurchase $p, ?PaymentLink $link): string
    {
        return match (true) {
            $p->status === 'refunded', $link?->status === 'refunded' => 'refunded',
            $p->status === 'active' && $p->updated_at?->gt(now()->subSeconds(self::SETTLING)) && PackageNotifier::sentBy($p) === null => 'paid',
            $p->status !== 'pending' => 'active',
            $link?->status === 'paid' => 'paid',
            $link?->processing_at !== null => 'processing',
            $link?->status === 'pending' && ($link->expires_at === null || $link->expires_at->isFuture()) => 'pending',
            default => 'expired',
        };
    }

    /** Quién es, si este navegador empezó la compra con el enlace personal de esa persona y todavía sirve. */
    private function visitor(Request $request, Workspace $ws, PackagePurchase $p): ?BookingVisitor
    {
        $cookie = $request->cookie(self::COOKIE);
        if (! is_string($cookie) || $cookie === '') {
            return null;
        }
        try {
            [$id, $token] = explode('|', Crypt::decryptString($cookie), 2) + ['', ''];
        } catch (DecryptException) {
            return null;
        }
        $visitor = $id === $p->id ? $this->links->open($ws, $token) : null;

        return $visitor?->contact?->id === $p->contact_id ? $visitor : null;
    }

    /** Si el paquete es de un solo servicio, va directo a ese. */
    private static function onlyService(PackagePurchase $p): ?string
    {
        $services = PackagePresenter::services($p->service_ids)->where('active', true);

        return $services->count() === 1 ? $services->first()?->slug : null;
    }

    /**
     * Por dónde le llegó su enlace para agendar, si de verdad salió. De una compra con datos escritos solo se nombra el canal del dato
     * que escribió: lo demás diría que esa persona ya es cliente.
     *
     * @return 'chat'|'whatsapp'|'email'|null
     */
    private static function sent(Workspace $ws, PackagePurchase $p, string $page): ?string
    {
        $sent = PackageNotifier::sentBy($p);
        if ($sent === null || ! $p->typed()) {
            return $sent;
        }

        return in_array($sent === 'chat' ? 'whatsapp' : $sent, TypedContact::of($ws, $page) ?? [], true) ? ($sent === 'chat' ? 'whatsapp' : $sent) : null;
    }

    private static function link(PackagePurchase $p): ?PaymentLink
    {
        return $p->payment_link_id !== null ? PaymentLink::query()->find($p->payment_link_id) : null;
    }
}
