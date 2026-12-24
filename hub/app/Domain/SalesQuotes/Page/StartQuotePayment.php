<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Page;

use App\Domain\Capture\Support\CaptureUrls;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Notices\QuoteTeamNotice;
use App\Domain\SalesQuotes\QuoteCharge;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Pagar» en la página del cliente (0.92.0): lo que toca ahora, con la pasarela del negocio. El cobro lo hace `QuoteCharge`; esto lleva a la
 * persona a pagar y, si la pasarela no responde, se lo dice con otra salida y le avisa al negocio.
 */
final class StartQuotePayment
{
    public function __construct(private readonly QuoteCharge $charge, private readonly QuotePage $page) {}

    public function handle(Request $request, Workspace $ws, string $key, SalesQuote $q): Response
    {
        $here = '/p/'.$key.'/cotizacion/'.QuoteLink::token($q);
        if ($q->status !== 'accepted') {
            return new RedirectResponse($here, 303); // primero la acepta
        }
        try {
            $link = $this->charge->handle($q, 'quote', null, $q->version, CaptureUrls::origin($request, $ws).$here);
        } catch (QuoteRefused) {
            return new RedirectResponse($here, 303); // ya está pagada, hay un pago en camino o no hay con qué cobrar: la página lo dice
        } catch (LockTimeoutException) {
            return $this->page->show($request, $ws, $key, $q, ['notice' => __('Estamos abriendo tu pago. Espera un momento y toca el botón otra vez.')], 503);
        } catch (ValidationException $e) {
            QuoteTeamNotice::linkFailed($ws, $q, $e);

            return $this->page->show($request, $ws, $key, $q, ['notice' => __('No pudimos abrir el pago. Inténtalo en unos minutos; :business ya sabe que falló.', ['business' => QuotePage::business($ws)]), 'failed' => true], 503);
        }

        return $link->url !== null ? new RedirectResponse($link->url, 303) : new RedirectResponse($here, 303);
    }
}
