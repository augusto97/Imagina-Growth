<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Page;

use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Notices\QuoteCopy;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\BotSignals;
use App\Support\Net\FormStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Aceptar» en la página del cliente (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): su nombre y su firma, con el dedo o escrita. Queda
 * aceptada la versión que tenía en la pantalla, con lo que marcó; si el negocio la cambió mientras la leía, ve qué cambió y decide otra vez.
 * Lo que escribió no se pierde: si falta algo, la página vuelve con sus datos.
 */
final class SignQuote
{
    public function __construct(private readonly QuoteDesk $desk, private readonly QuotePage $page, private readonly QuoteCopy $copy) {}

    public function handle(Request $request, Workspace $ws, string $key, SalesQuote $q): Response
    {
        if (BotSignals::tooFast(self::shownAt($request, $q), now()->getTimestamp())) {
            return $this->again($request, $ws, $key, $q, ['notice' => BotSignals::tooFastNotice()], 422);
        }
        try {
            $by = QuoteAcceptance::contact((int) $request->input('v'), QuotePage::chosen(['v' => 1] + $request->all()) ?? [], self::name($request), self::signature($request));
            $now = $this->desk->accept($q, $by);
        } catch (QuoteRefused $e) {
            return match ($e->reason) {
                'no_name' => $this->again($request, $ws, $key, $q, ['errors' => ['nombre' => __('Escribe tu nombre y tu apellido.')]], 422),
                'no_signature' => $this->again($request, $ws, $key, $q, ['errors' => ['firma' => __('Falta tu firma: hazla en el recuadro o elige firmar con tu nombre.')]], 422),
                'empty' => $this->again($request, $ws, $key, $q, ['notice' => __('Marca al menos una de las opciones para aceptar.')], 422),
                'changed' => $this->again($request, $ws, $key, $q->refresh()->load('items'), ['changed' => QuoteTexts::changes($e->changes, $q->currency, QuoteDesk::timezoneOf($ws))], 409),
                default => $this->to($key, $q), // venció o la retiraron mientras tanto: la página lo dice
            };
        }

        $this->copy->accepted($ws, $now); // aquí mismo, para que la página pueda decir por dónde le llegó

        // Dos toques son una aceptación; si fue otra persona con el mismo enlace, ve quién.
        return $this->to($key, $q, $now->accepted_name === $by->name ? 'si' : 'ya');
    }

    /** @param array<string, mixed> $with */
    private function again(Request $request, Workspace $ws, string $key, SalesQuote $q, array $with, int $status): Response
    {
        return $this->page->show($request, $ws, $key, $q, $with + ['stamp' => FormStamp::keep('sales-quote:'.$q->id, $request->input('_t')), 'old' => [
            'v' => $request->input('v'), 'con' => $request->input('con'), 'nombre' => is_string($name = $request->input('nombre')) ? mb_substr($name, 0, 120) : '',
            'modo' => $request->input('modo') === 'dedo' ? 'dedo' : 'nombre',
        ]], $status);
    }

    private function to(string $key, SalesQuote $q, ?string $said = null): RedirectResponse
    {
        return new RedirectResponse('/p/'.$key.'/cotizacion/'.QuoteLink::token($q).($said !== null ? '?listo='.$said : ''), 303);
    }

    /** Un nombre lleva letras: «...» o «123» no dicen quién acepta. */
    private static function name(Request $request): string
    {
        $name = $request->input('nombre');

        return is_string($name) && preg_match('/\p{L}.*\p{L}/us', $name) === 1 ? $name : '';
    }

    /** @throws QuoteRefused */
    private static function signature(Request $request): ?string
    {
        if ($request->input('modo') !== 'dedo') {
            return null; // su nombre escrito es la firma
        }
        $image = $request->input('firma');
        if (! is_string($image) || strlen($image) > QuoteAcceptance::MAX_SIGNATURE || ! SignatureImage::drawn($image)) {
            throw QuoteRefused::because('no_signature');
        }

        return $image;
    }

    /** Cuándo se pintó la página; null si el sello ya no sirve: dejarla abierta toda la tarde no es de un robot. */
    private static function shownAt(Request $request, SalesQuote $q): ?int
    {
        $age = FormStamp::age('sales-quote:'.$q->id, $request->input('_t'));

        return $age !== null ? now()->getTimestamp() - $age : null;
    }
}
