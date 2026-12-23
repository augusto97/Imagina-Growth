<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Access\BookingVisitor;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PackageNotSellable;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackageNotifier;
use App\Domain\Bookings\Packages\PackagePageLink;
use App\Domain\Bookings\Packages\SellPackage;
use App\Domain\Bookings\Support\BookingPagePreview;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\BotSignals;
use App\Support\Net\ClientIp;
use App\Support\Net\FormStamp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Comprar un paquete en la página de reservas (0.83.0, docs/diseno/paquetes-sesiones.md §3.1): qué trae, los datos de la persona (con su
 * enlace personal no se piden) y el pago. Lleva a la página de la compra (`PackagePurchasePage`), que tiene el botón de pagar y a la que
 * vuelve la pasarela.
 *
 * Las mismas defensas de una reserva: sello de tiempo, campo trampa, topes por red y por persona. Y la misma neutralidad: lo que
 * alguien escribe no prueba quién es, así que su compra siempre es nueva (nunca el enlace que esa persona ya tenía) y nada dice si ya es
 * cliente. Sin sesión ni CSRF (routes/public).
 */
final class PackagePageController
{
    public function __construct(
        private readonly BookingEntry $entry,
        private readonly PublicBooking $public,
        private readonly BookingPageParts $parts,
        private readonly PackageCards $cards,
        private readonly PackagePurchasePage $purchases,
    ) {}

    /** GET /p/{key}/reservar/paquete/{pkg_…} */
    public function show(Request $request, string $key, string $package): Response
    {
        return $this->entry->visit($request, $key, null, fn (Workspace $ws, BookingVisitor $visitor): Response => $this->offer($request, $ws, $key, $package, $visitor));
    }

    /** GET /p/{key}/reservar/mi/{token}/paquete/{pkg_…} */
    public function mine(Request $request, string $key, string $token, string $package): Response
    {
        return $this->entry->visit($request, $key, $token, fn (Workspace $ws, BookingVisitor $visitor): Response => $this->offer($request, $ws, $key, $package, $visitor));
    }

    /** POST /p/{key}/reservar/paquete/{pkg_…} (formulario) */
    public function store(Request $request, string $key, string $package): Response
    {
        return $this->entry->visit($request, $key, null, fn (Workspace $ws, BookingVisitor $visitor, ?Site $site): Response => $this->buy($request, $ws, $site, $key, $package, $visitor), 'package', 10);
    }

    /** POST /p/{key}/reservar/mi/{token}/paquete/{pkg_…} */
    public function mineStore(Request $request, string $key, string $token, string $package): Response
    {
        return $this->entry->visit($request, $key, $token, fn (Workspace $ws, BookingVisitor $visitor, ?Site $site): Response => $this->buy($request, $ws, $site, $key, $package, $visitor, $token), 'package', 10);
    }

    /** GET /p/{key}/cita/paquete/{clave} — la compra: pagar, «pago en proceso», lista, vencida o devuelta */
    public function purchase(Request $request, string $key, string $token): Response
    {
        return $this->found($request, $key, $token, 'manage', fn (Workspace $ws, PackagePurchase $p): Response => $this->purchases->show($request, $ws, $key, $p));
    }

    /** GET /p/{key}/cita/paquete/{clave}/estado — `{state}`: la página pregunta si ya llegó el pago */
    public function status(Request $request, string $key, string $token): Response
    {
        return $this->found($request, $key, $token, 'manage-state', fn (Workspace $ws, PackagePurchase $p): Response => response()->json(['state' => $this->purchases->status($request, $ws, $p)])
            ->withHeaders(['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex', 'Referrer-Policy' => 'no-referrer']));
    }

    private function offer(Request $request, Workspace $ws, string $key, string $id, BookingVisitor $visitor): Response
    {
        $preview = ! $visitor->known() && BookingPagePreview::apply($ws, $request->query('vista'));
        $package = BookingSettings::for($ws)['enabled'] || $preview ? $this->cards->find($ws, $id) : null;

        return $package !== null ? $this->page($request, $ws, $key, $package, $visitor, preview: $preview) : $this->public->missing($ws);
    }

    /**
     * @param  array<string, string>  $errors
     * @param  array<string, mixed>  $old
     */
    private function page(Request $request, Workspace $ws, string $key, BookingPackage $package, BookingVisitor $visitor, array $errors = [], array $old = [], int $status = 200, bool $preview = false): Response
    {
        $settings = self::settings($ws);
        $carry = BookingContactForm::carry($request, $preview);
        $client = $old['client_id'] ?? null;

        return $this->public->view('bookings.package', $ws, $this->parts->brand($ws, $key) + [
            'settings' => $settings, 'preview' => $preview, 'package' => $this->cards->card($ws, $package), 'servicesUrl' => BookingPageParts::base($key).$visitor->path().BookingPageParts::query($carry),
            'action' => PackageCards::buyUrl($key, $visitor, $package), 'who' => $visitor->known() ? $visitor->who() : null, 'errors' => $errors, 'old' => $old, 'carry' => $carry,
            'consents' => $visitor->known() ? [] : BookingContactForm::consents($ws, $settings), 'stamp' => FormStamp::keep(BookingPageController::stampScope($ws), $old['t'] ?? null),
            // Dos toques al botón, o volver a enviar los mismos datos, son la misma compra.
            'clientId' => is_string($client) && Str::isUuid($client) ? $client : (string) Str::uuid(),
        ] + ($visitor->known() ? ['askUrl' => null] : BookingEntry::ask($key)), $status);
    }

    private function buy(Request $request, Workspace $ws, ?Site $site, string $key, string $id, BookingVisitor $visitor, ?string $token = null): Response
    {
        $package = BookingSettings::for($ws)['enabled'] ? $this->cards->find($ws, $id) : null;
        if ($package === null) {
            return $this->public->missing($ws);
        }
        $again = fn (string|array $errors, int $status, array $except = []): Response => $this->page($request, $ws, $key, $package, $visitor, is_array($errors) ? $errors : ['form' => $errors], $request->except($except), $status);
        // Las señales de persona de una reserva (0.67.0, B7): un robot vuelve a la página sin que pase nada. Un envío muy rápido
        // vuelve con lo que escribió y un aviso, salvo con su enlace, que no tiene nada que llenar (0.84.0).
        $age = FormStamp::age(BookingPageController::stampScope($ws), $request->input('t'));
        $now = now()->getTimestamp();
        if (BotSignals::trapped($request->all())) {
            return self::to(PackageCards::buyUrl($key, $visitor, $package));
        }
        if ($age === null) {
            return $again(__('La página estuvo abierta mucho tiempo. Revisa tus datos y vuelve a enviarlos.'), 422, ['t']);
        }
        if (! $visitor->known() && BotSignals::tooFast($now - $age, $now)) {
            return $again(BotSignals::tooFastNotice(), 422);
        }
        $settings = self::settings($ws);
        $validator = Validator::make($request->all(), $visitor->known() ? [] : ['client_id' => ['required', 'uuid']] + BookingContactForm::rules($settings), [], BookingContactForm::names());
        if ($validator->fails()) {
            return $again(BookingContactForm::flat($validator->errors()->toArray()), 422);
        }
        // Compras empezadas desde una misma red al día en este negocio: cada una crea un enlace en su pasarela.
        $daily = 'igr-package-day:'.$ws->id.':'.ClientIp::key($request);
        if (RateLimiter::tooManyAttempts($daily, max(1, (int) config('igr-public.forms.packages_per_network_per_day', 10)))) {
            $response = $again(__('Recibimos muchas compras seguidas desde tu conexión. Escríbenos directamente para comprarlo.'), 429);
            $response->headers->set('Retry-After', (string) RateLimiter::availableIn($daily));

            return $response;
        }
        $neutral = __('No pudimos abrir el pago con esos datos. Escríbenos y te ayudamos.');
        try {
            $contact = $visitor->contact ?? BookingContactForm::capture($request, $ws, $site, $settings);
            // El toque repetido se reconoce por el formulario y la persona: si vuelve atrás y corrige sus datos, es otra compra.
            // Con su enlace personal no hace falta: se le devuelve el pago que ya tiene abierto (`PackagePurchase::typed`).
            $clientId = $visitor->known() ? null : Uuid::uuid5((string) $request->input('client_id'), $package->id.'|'.$contact->id)->toString();
            if ($clientId !== null && self::tooManyOpen($contact, $clientId)) {
                return $again($neutral, 422);
            }
            $sale = app(SellPackage::class)->link($ws, $package, $contact, 'booking', clientId: $clientId, reuse: $visitor->known());
        } catch (PackageNotSellable $e) {
            // Solo quien entró con su enlace puede tener aquí un pago en proceso; lo demás es que justo dejó de venderse.
            return $e->reason === 'processing' && $visitor->known() ? $again(__('Ya tienes un pago en proceso por este paquete. No pagues otra vez: apenas se apruebe te confirmamos.'), 409) : $this->public->missing($ws);
        } catch (InvalidArgumentException $e) {
            return $again([$visitor->known() ? 'form' : 'phone' => $e->getMessage()], 422);
        } catch (BookingBusy) {
            return $again(__('Hay varias compras a la vez. Inténtalo de nuevo.'), 409);
        } catch (PaymentLinkFailed) {
            return $again(__('No pudimos abrir el pago. Inténtalo de nuevo en unos minutos o escríbenos.'), 503);
        }
        if ($sale->created) {
            RateLimiter::hit($daily, 86400);
        }
        $page = PackagePageLink::token($sale->purchase);
        if (! $visitor->known()) {
            // La página solo nombra los canales de los datos que escribió: lo demás diría que esa persona ya es cliente.
            TypedContact::remember($ws, $page, BookingContactForm::typed($request));
        }
        $response = self::to(BookingPageParts::base($key).'/cita/paquete/'.$page);
        if ($token !== null) {
            $response->headers->setCookie(PackagePurchasePage::cookie($request, $key, $sale->purchase, $token));
        }

        return $response;
    }

    /** ¿Ya empezó varias compras sin pagarlas en las últimas 24 horas? Es alguien usando el dato de otro. */
    private static function tooManyOpen(Contact $contact, string $clientId): bool
    {
        return PackagePurchase::query()->where('contact_id', $contact->id)->where('status', 'pending')->where('via', 'booking')->whereNull('created_by')->whereNotNull('client_id')->where('client_id', '!=', $clientId)
            ->where('created_at', '>', now()->subDay())->count() >= max(1, (int) config('igr-public.forms.packages_unpaid_per_day', 3));
    }

    /**
     * Los datos que se piden: los de una reserva, siempre con el correo a la vista. Es obligatorio si el negocio no puede escribirle
     * primero por WhatsApp: ahí es por donde le llega con qué agendar lo que acaba de pagar.
     *
     * @return array<string, mixed>
     */
    private static function settings(Workspace $ws): array
    {
        $settings = BookingSettings::for($ws);

        return ['ask_email' => true, 'require_email' => $settings['require_email'] || PackageNotifier::whatsApp() === null] + $settings;
    }

    /** @param Closure(Workspace, PackagePurchase): Response $answer */
    private function found(Request $request, string $key, string $token, string $bucket, Closure $answer): Response
    {
        $ctx = $this->public->resolve($key);
        if ($ctx === null || $this->public->limited($request, $bucket, 60)) {
            return $this->public->missing(null, $ctx === null ? 404 : 429);
        }
        $ws = $ctx[0];

        return PublicBooking::run($ws, function () use ($ws, $token, $answer): Response {
            $purchase = PackagePageLink::find($ws, $token);

            return $purchase !== null ? $answer($ws, $purchase) : $this->public->missing($ws);
        });
    }

    private static function to(string $url): Response
    {
        return redirect()->to($url, 303)->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
    }
}
