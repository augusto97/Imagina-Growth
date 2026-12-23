<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Access\SendRequestedLink;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\BotSignals;
use App\Support\Net\ClientIp;
use App\Support\Net\FormStamp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * «¿Ya eres cliente? Pide tu enlace para agendar con lo que tienes» (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.3 y §8.9):
 * `/p/{clave}/reservar/mi-enlace`. Siempre responde lo mismo y sin buscar a nadie: lo decide `SendRequestedLink` en la cola,
 * así ni el texto ni el tiempo dicen quién es cliente.
 */
final class BookingLinkController
{
    public function __construct(private readonly PublicBooking $public, private readonly BookingPageParts $parts) {}

    /** GET /p/{key}/reservar/mi-enlace */
    public function ask(Request $request, string $key): Response
    {
        return $this->with($request, $key, 'page', 60, fn (Workspace $workspace): Response => $this->form($workspace, $key, step: $request->query('listo') === '1' ? 'sent' : 'ask'));
    }

    /** POST /p/{key}/reservar/mi-enlace {email} */
    public function send(Request $request, string $key): Response
    {
        return $this->with($request, $key, 'link', 5, function (Workspace $workspace) use ($request, $key): Response {
            $age = FormStamp::age(BookingPageController::stampScope($workspace), $request->input('t'));
            $now = now()->getTimestamp();
            $email = trim((string) (is_string($request->input('email')) ? $request->input('email') : ''));
            if ($age === null) {
                return $this->form($workspace, $key, __('La página estuvo abierta mucho tiempo. Vuelve a enviar tu correo.'), 422);
            }
            if (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return $this->form($workspace, $key, __('Escribe un correo válido.'), 422, $request);
            }
            // Con el correo puesto por el navegador se envía enseguida: antes decía «revisa tu correo» sin mandar nada (0.84.0).
            if (BotSignals::tooFast($now - $age, $now)) {
                return $this->form($workspace, $key, BotSignals::tooFastNotice(), 422, $request);
            }
            $daily = 'igr-booking-link-day:'.$workspace->id.':'.ClientIp::key($request);
            if (! RateLimiter::attempt($daily, max(1, (int) config('igr-public.forms.booking_links_per_network_per_day', 20)), fn () => true, 86400)) {
                $response = $this->form($workspace, $key, __('Recibimos muchos pedidos desde tu conexión. Escríbenos directamente para agendar.'), 429);
                $response->headers->set('Retry-After', (string) RateLimiter::availableIn($daily));

                return $response;
            }
            // Un robot ve la misma respuesta y no sale nada.
            if (! BotSignals::trapped($request->all())) {
                SendRequestedLink::dispatch($workspace->id, $email);
            }

            return redirect()->to(BookingPageParts::base($key).'/reservar/mi-enlace?listo=1', 303)->withHeaders(['Cache-Control' => 'no-store, private']);
        });
    }

    /** @param callable(Workspace): Response $answer */
    private function with(Request $request, string $key, string $bucket, int $perMinute, callable $answer): Response
    {
        $ctx = $this->public->resolve($key);
        if ($ctx === null || $this->public->limited($request, $bucket, $perMinute)) {
            return $this->public->missing(null, $ctx === null ? 404 : 429);
        }
        $workspace = $ctx[0];
        if (! $this->public->bookable($workspace)) {
            return $this->public->missing($workspace);
        }

        return PublicBooking::run($workspace, fn (): Response => BookingSettings::for($workspace)['enabled'] && app(BookingRules::class)->usesLinks()
            ? $answer($workspace) : $this->public->missing($workspace));
    }

    /** @param  Request|null  $sent  lo que envió, para no volver a escribirlo */
    private function form(Workspace $workspace, string $key, ?string $error = null, int $status = 200, ?Request $sent = null, string $step = 'ask'): Response
    {
        $email = $sent?->input('email');

        return $this->public->view('bookings.access', $workspace, $this->parts->brand($workspace, $key) + [
            'step' => $step, 'error' => $error, 'action' => BookingPageParts::base($key).'/reservar/mi-enlace', 'backUrl' => BookingPageParts::base($key).'/reservar',
            'stamp' => FormStamp::keep(BookingPageController::stampScope($workspace), $sent?->input('t')), 'email' => is_string($email) ? mb_substr($email, 0, 255) : '',
            'askPackages' => app(BookingRules::class)->packagesInUse(),
        ], $status);
    }
}
