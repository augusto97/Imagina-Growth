<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Http\Panel;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Panel\QuoteAccess;
use App\Domain\SalesQuotes\Panel\QuotePreview;
use App\Domain\SalesQuotes\Paper\QuotePaper;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Ver una cotización como la va a ver el cliente y bajarla en PDF, desde el panel (0.92.0, docs/diseno/venta-en-el-chat.md §2.2). Mirarla aquí no cuenta como abrirla. */
final class QuotePaperController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly QuoteDesk $desk) {}

    /**
     * POST sales-quotes/{quote}/preview {…lo que se escribió} — la página del cliente, con lo que todavía no se ha guardado de una que él ya tiene. No guarda
     * nada: hace el cambio de verdad y lo devuelve. Sin nada escrito, como está.
     */
    public function preview(Request $request, string $quote): JsonResponse
    {
        $model = QuoteAccess::find($quote);
        $ws = $this->current->get();
        if (! $request->has('lines')) {
            return response()->json(['html' => QuotePreview::html($ws, $model)]);
        }
        $input = QuoteInput::from($request->all());
        DB::beginTransaction();
        try {
            // Una que todavía no tiene precios se puede mirar: solo no se puede mandar.
            $html = QuotePreview::html($ws, $this->desk->change(QuoteAccess::change($quote), $input, $model->revision));
        } catch (QuoteRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
        } finally {
            DB::rollBack();
        }

        return response()->json(['html' => $html]);
    }

    public function pdf(string $quote): Response
    {
        $model = QuoteAccess::find($quote);

        return self::download($model, PublicBooking::run($this->current->get(), fn (): string => QuotePaper::pdf($this->current->get(), $model)));
    }

    public static function download(SalesQuote $quote, string $pdf): Response
    {
        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.QuotePaper::file($quote).'"', 'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff']);
    }
}
