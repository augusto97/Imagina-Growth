<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Http\Public;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Quotes\Support\QuotePage as QuoteHost;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuotePage;
use App\Domain\SalesQuotes\Page\QuotePayment;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\Page\QuoteVisit;
use App\Domain\SalesQuotes\Page\SignQuote;
use App\Domain\SalesQuotes\Page\StartQuotePayment;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\DeclineReasons;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\BotSignals;
use App\Support\Net\PublicLimit;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * La página pública de una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): `/p/{clave}/cotizacion/{token}`. Todo funciona con
 * formularios de siempre: el JavaScript de la página lo hace más cómodo, no más posible. Aquí se decide quién entra y a dónde vuelve; lo que
 * se lee lo arma `QuotePage` y lo que cambia la cotización lo hace `QuoteDesk`.
 */
final class QuotePageController
{
    public function __construct(
        private readonly PublicBooking $public,
        private readonly QuotePage $page,
        private readonly QuoteDesk $desk,
        private readonly QuoteVisit $visit,
    ) {}

    public function show(Request $request, string $publicKey, string $token, QuotePayment $payment): Response
    {
        return $this->open($request, $publicKey, $token, 'page', 90, function (Workspace $ws, SalesQuote $q) use ($request, $publicKey, $payment): Response {
            if ($this->visit->signed($request, $ws)) {
                return $this->to($publicKey, $q)->withCookie($this->visit->cookie($request, $ws));
            }
            if (QuotePayment::isBack($request)) {
                $payment->ask($ws, $q); // también sin JavaScript
                $q->refresh();
            }
            $page = $this->page->show($request, $ws, $publicKey, $q);
            if ($this->visit->fromTeam($request, $ws) && ! $this->visit->marked($request, $ws)) {
                $page->headers->setCookie($this->visit->cookie($request, $ws));
            }

            return $page;
        });
    }

    /** La cuenta con lo que marcó. */
    public function total(Request $request, string $publicKey, string $token): Response
    {
        return $this->open($request, $publicKey, $token, 'total', 120, fn (Workspace $ws, SalesQuote $q): Response => response()->json($this->page->total($request, $q))
            ->withHeaders(['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex']));
    }

    /** Si algo cambió mientras la tenía abierta. Al volver de pagar, le pregunta a la pasarela. */
    public function state(Request $request, string $publicKey, string $token, QuotePayment $payment): Response
    {
        return $this->open($request, $publicKey, $token, 'state', 60, function (Workspace $ws, SalesQuote $q) use ($request, $payment): Response {
            if ($request->query('volvio') === '1') {
                $payment->ask($ws, $q);
                $q->refresh();
            }

            return response()->json(['pulse' => $this->page->pulse($q), 'version' => $q->version])->withHeaders(['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex']);
        });
    }

    /** La página avisa que alguien la está mirando. Responde igual si no cuenta: a un robot no se le explica por qué. */
    public function opened(Request $request, string $publicKey, string $token): Response
    {
        return $this->open($request, $publicKey, $token, 'opened', 20, function (Workspace $ws, SalesQuote $q) use ($request): Response {
            if ($this->visit->isPerson($request, $ws, $q)) {
                $this->desk->opened($q);
            }

            return response()->noContent();
        });
    }

    public function accept(Request $request, string $publicKey, string $token, SignQuote $sign): Response
    {
        return $this->open($request, $publicKey, $token, 'accept', 12, fn (Workspace $ws, SalesQuote $q): Response => BotSignals::trapped($request->all())
            ? $this->to($publicKey, $q) : $sign->handle($request, $ws, $publicKey, $q));
    }

    /** Ya firmó: escribe el código que le llegó, o pide otro. */
    public function code(Request $request, string $publicKey, string $token, SignQuote $sign): Response
    {
        return $this->open($request, $publicKey, $token, 'code', 20, fn (Workspace $ws, SalesQuote $q): Response => $sign->code($request, $ws, $publicKey, $q));
    }

    public function pay(Request $request, string $publicKey, string $token, StartQuotePayment $start): Response
    {
        return $this->open($request, $publicKey, $token, 'pay', 12, fn (Workspace $ws, SalesQuote $q): Response => $start->handle($request, $ws, $publicKey, $q));
    }

    /**
     * «Tengo una pregunta»: le avisa a quien la hizo y abre el WhatsApp del negocio con el número de la cotización ya escrito. También por ahí
     * dice que la quiere aceptar, si el negocio pide un código y no hay a dónde mandárselo.
     */
    public function ask(Request $request, string $publicKey, string $token, QuotePayment $payment): Response
    {
        return $this->open($request, $publicKey, $token, 'ask', 12, function (Workspace $ws, SalesQuote $q) use ($request, $publicKey, $payment): Response {
            if (! $this->visit->fromTeam($request, $ws)) {
                $this->quietly(fn () => $this->desk->asked($q, 'question'));
            }
            $digits = $payment->talk($ws, $q);

            $quote = ['quote' => mb_strtolower(QuoteTexts::numbered($q))];
            $says = $request->input('para') === 'aceptar' ? __('Hola, quiero aceptar la :quote.', $quote) : __('Hola, tengo una pregunta sobre la :quote:', $quote).' ';

            return $digits === null ? $this->to($publicKey, $q) : new RedirectResponse('https://wa.me/'.$digits.'?text='.rawurlencode((string) $says), 303);
        });
    }

    /** «No por ahora», con el motivo si lo quiere decir. */
    public function decline(Request $request, string $publicKey, string $token): Response
    {
        return $this->open($request, $publicKey, $token, 'decline', 12, function (Workspace $ws, SalesQuote $q) use ($request, $publicKey): Response {
            $reason = $request->input('motivo');
            $this->quietly(fn () => $this->desk->decline($q, 'contact', is_string($reason) && isset(DeclineReasons::forClient($ws->id)[$reason]) ? $reason : null));

            return $this->to($publicKey, $q, 'no');
        });
    }

    /** «Pedir que la actualicen»: ya venció. */
    public function renew(Request $request, string $publicKey, string $token): Response
    {
        return $this->open($request, $publicKey, $token, 'renew', 12, function (Workspace $ws, SalesQuote $q) use ($publicKey): Response {
            if (QuotePage::state($q) === 'expired') {
                $this->quietly(fn () => $this->desk->asked($q, 'renew'));
            }

            return $this->to($publicKey, $q, 'actualizar');
        });
    }

    /** @param Closure(Workspace, SalesQuote): Response $do */
    private function open(Request $request, string $publicKey, string $token, string $bucket, int $perMinute, Closure $do): Response
    {
        $found = $this->public->resolve($publicKey);
        $ws = $found[0] ?? null;
        if ($ws === null || ! QuoteHost::hostAllows($request, $ws)) {
            return $this->page->missing(null);
        }
        if ($this->public->limited($request, 'sales-quote-'.$bucket, $perMinute)) {
            return response(PublicLimit::message(), 429)->withHeaders(['Retry-After' => '60', 'Cache-Control' => 'no-store, private', 'Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return PublicBooking::run($ws, function () use ($ws, $token, $do): Response {
            $quote = QuoteLink::find($ws, $token);

            return $quote === null ? $this->page->missing($ws) : $do($ws, $quote->load('items'));
        });
    }

    private function to(string $publicKey, SalesQuote $q, ?string $said = null): RedirectResponse
    {
        return new RedirectResponse('/p/'.$publicKey.'/cotizacion/'.QuoteLink::token($q).($said !== null ? '?listo='.$said : ''), 303);
    }

    /** Lo que ya no se puede (se retiró, ya la aceptaron) no es un error para la persona: la página le muestra cómo está. */
    private function quietly(Closure $do): void
    {
        try {
            $do();
        } catch (QuoteRefused) {
            // La página dice en qué va.
        }
    }
}
