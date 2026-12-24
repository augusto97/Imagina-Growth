<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Page;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Messaging\WebChat\Verify\CheckPerson;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\Notices\QuoteCode;
use App\Domain\SalesQuotes\Notices\QuoteCopy;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\DeclineReasons;
use App\Domain\SalesQuotes\Support\QuoteContent;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\FormStamp;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * La página de una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): arma lo que se lee en cada estado. Todo sale de
 * `QuoteContent`, así que lo que la persona ve es lo que queda guardado cuando acepta. Corre con el espacio de trabajo activo y en su
 * idioma. Mostrarla no cambia nada: abrirla de verdad la cuenta `QuoteVisit`.
 *
 * @phpstan-import-type Content from QuoteContent
 */
final class QuotePage
{
    /** La ruta del PDF (la hace quien arma el papel): con ella aparece «Descargar en PDF»; sin ella, «Imprimir o guardar en PDF». */
    public const PDF_ROUTE = 'sales-quote.pdf';

    /** Días que faltan para que «Quedan 2 días» llame la atención. */
    private const SOON = 3;

    public function __construct(private readonly Branding $branding, private readonly QuotePayment $payment, private readonly QuoteVisit $visit, private readonly AcceptCode $codes, private readonly QuoteCode $code) {}

    /**
     * @param  array<string, mixed>  $with  lo que cambia al volver de un formulario: `errors`, `notice`, `changed`, `failed`, `old`, `step`, `codeError`
     */
    public function show(Request $request, Workspace $ws, string $key, SalesQuote $q, array $with = [], int $status = 200): Response
    {
        $state = self::state($q);
        if (in_array($state, ['open', 'declined'], true)) {
            $with += $this->signing($request, $ws, $q, $with);
        }
        $old = (array) ($with['old'] ?? []);
        $chosen = $state === 'accepted' ? null : self::chosen($old !== [] ? $old : $request->query->all());

        return $this->render($ws, $q, $state, $chosen, $with + [
            'base' => '/p/'.$key.'/cotizacion/'.QuoteLink::token($q),
            'team' => $this->visit->fromTeam($request, $ws),
            'back' => QuotePayment::isBack($request),
            'said' => is_string($request->query('listo')) ? $request->query('listo') : null,
            'preview' => false,
        ], $status);
    }

    /**
     * Ya firmó y falta el código, o vuelve a corregir lo que firmó. Si el negocio la cambió mientras lo buscaba, ve qué cambió.
     *
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    private function signing(Request $request, Workspace $ws, SalesQuote $q, array $with): array
    {
        $step = $with['step'] ?? $request->query('codigo');
        $signed = $this->codes->signed($ws, $q, $step ?? $request->query('corregir'));
        if ($signed === null) {
            return $step === null || isset($with['changed']) ? [] : ['notice' => __('Se venció el tiempo para escribir el código. Firma otra vez y te llega uno nuevo.')];
        }
        if ($signed['v'] !== $q->version) {
            $was = QuoteContent::atVersion($q, $signed['v']);

            return ['old' => self::typed($signed), 'changed' => $was !== null ? QuoteTexts::changes(QuoteContent::changes($was, QuoteContent::of($q)), $q->currency, QuoteDesk::timezoneOf($ws)) : []];
        }

        return ['old' => self::typed($signed)] + ($step !== null && is_string($step) ? ['code' => $this->codes->view($ws, $q, $step)] : []);
    }

    /**
     * Lo que firmó, como lo muestra el formulario.
     *
     * @param  array{v: int, con: list<string>, nombre: string, firma: string|null}  $signed
     * @return array<string, mixed>
     */
    public static function typed(array $signed): array
    {
        return ['v' => $signed['v'], 'con' => $signed['con'], 'nombre' => $signed['nombre'], 'modo' => $signed['firma'] !== null ? 'dedo' : 'nombre'];
    }

    /** Cómo la va a ver el cliente, para el equipo: también un borrador. Desde aquí no se acepta ni se paga. */
    public function preview(Workspace $ws, SalesQuote $q): Response
    {
        return $this->render($ws, $q, $q->sent_at === null ? 'open' : self::state($q), null, ['base' => '', 'team' => false, 'back' => false, 'said' => null, 'preview' => true]);
    }

    /**
     * La cuenta con lo que marcó, para cambiarla sin recargar.
     *
     * @return array{changed: bool, total: string, deposit: string|null, html: string}
     */
    public function total(Request $request, SalesQuote $q): array
    {
        $content = QuoteContent::of($q, self::chosen($request->query->all()));
        $account = self::account($content);

        return [
            'changed' => (int) $request->query('v') !== $q->version || self::state($q) === 'accepted',
            'total' => $account['total'],
            'deposit' => $account['deposit'],
            'html' => view('sales-quotes._account', ['account' => $account])->render(),
        ];
    }

    /**
     * Lo que se muestra. Una que rechazó o que venció no se acepta después de su día, y una aceptada ya no vence.
     *
     * @return 'open'|'declined'|'expired'|'accepted'|'cancelled'
     */
    public static function state(SalesQuote $q): string
    {
        return match (true) {
            $q->status === 'accepted' => 'accepted',
            $q->status === 'cancelled' => 'cancelled',
            $q->status === 'expired', $q->lapsed() => 'expired',
            $q->status === 'declined' => 'declined',
            default => 'open',
        };
    }

    /** Lo que mira la página abierta para saber si algo cambió: el estado, la versión y cómo va el pago. Sin nada de lo que dice. */
    public function pulse(SalesQuote $q): string
    {
        return substr(hash('sha256', implode('|', [self::state($q), $q->version, $q->valid_until?->toDateString(), $this->payment->pulse($q)])), 0, 16);
    }

    /**
     * Los opcionales que marcó. Null si todavía no ha tocado nada: van como los dejó el negocio.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<string>|null
     */
    public static function chosen(array $data): ?array
    {
        return isset($data['v']) ? array_values(array_filter(array_slice((array) ($data['con'] ?? []), 0, 200), 'is_string')) : null;
    }

    /**
     * @param  list<string>|null  $chosen
     * @param  array<string, mixed>  $with
     */
    private function render(Workspace $ws, SalesQuote $q, string $state, ?array $chosen, array $with, int $status = 200): Response
    {
        $tz = QuoteDesk::timezoneOf($ws);
        $content = QuoteContent::of($q, $chosen);
        $person = QuoteTexts::person(self::known($q));
        $show = $state !== 'cancelled';
        $pdf = Route::has(self::PDF_ROUTE) && ! $with['preview'] && $show;

        return $this->respond('sales-quotes.page', $ws, $with + [
            'state' => $state,
            'pulse' => $this->pulse($q),
            'version' => $q->version,
            'number' => QuoteTexts::numbered($q),
            'title' => $q->title !== null && $q->title !== '' ? $q->title : ($person !== null ? __('Cotización para :name', ['name' => $person]) : __('Tu cotización')),
            'person' => $q->title !== null && $q->title !== '' ? $person : null, // sin título, el título ya dice para quién es
            'sentOn' => $q->sent_at !== null ? QuoteTexts::day($q->sent_at, $tz) : null,
            'until' => $q->expires_at !== null ? QuoteTexts::day($q->expires_at, $tz) : null,
            'left' => $q->expires_at !== null && $state === 'open' ? QuoteTexts::left($q->expires_at, $tz) : null,
            'soon' => $q->expires_at !== null && $q->expires_at->lt(now()->addDays(self::SOON)),
            'lines' => $show ? self::lines($content, $state === 'accepted') : [],
            'options' => $show && $state !== 'accepted' ? self::options($content) : [],
            'account' => $show ? self::account($content) : null,
            'plan' => $q->deposit_type !== 'none', // el anticipo puede cambiar con lo que marque
            'terms' => $show ? $content['terms'] : null,
            'money' => $this->payment->view($ws, $q, $state),
            'accepted' => $state === 'accepted' ? $this->accepted($q, $tz) : null,
            'changes' => $state === 'open' ? self::sinceLast($q, $content, $tz) : [],
            'reasons' => DeclineReasons::forClient($ws->id),
            'question' => $this->payment->talk($ws, $q),
            'renewAsked' => $state === 'expired' && self::askedToday($q, 'renew', $tz),
            'ways' => $q->verify && ! $with['preview'] && in_array($state, ['open', 'declined'], true) ? $this->code->ways($ws, $q) : null,
            'stamp' => FormStamp::issue('sales-quote:'.$q->id),
            'pdfUrl' => $pdf ? $with['base'].'/pdf' : null,
            'errors' => [], 'notice' => null, 'old' => [], 'changed' => null, 'failed' => false, 'code' => null, 'codeError' => null, 'copy' => $state === 'accepted' && $with['said'] === 'si' ? QuoteCopy::sentBy($q) : null,
        ], $status);
    }

    /**
     * La marca del negocio y los encabezados: sin caché, sin buscadores, sin decirle a nadie la dirección y sin correr nada ajeno.
     *
     * @param  array<string, mixed>  $data
     */
    private function respond(string $view, ?Workspace $ws, array $data, int $status): Response
    {
        $profile = $ws !== null ? BusinessProfile::for($ws) : null;
        $logo = $ws !== null ? BusinessProfile::logo($ws) : '';
        $brand = $ws !== null ? $this->branding->for($ws) : null;
        $business = $ws !== null ? self::business($ws) : 'Imagina Growth';
        $privacy = $ws?->getAttribute('privacy_policy_url');
        $nonce = Str::random(24);

        return response()->view($view, $data + [
            'lang' => PublicBooking::lang($ws),
            'nonce' => $nonce,
            'colors' => QuotePalette::for(PublicBooking::accent($ws, $brand?->primaryColor)),
            'business' => $business,
            'initial' => mb_strtoupper(mb_substr(trim($business), 0, 1)) ?: 'A',
            'logo' => str_starts_with($logo, 'https://') || str_starts_with($logo, 'data:image/') ? $logo : null,
            'address' => trim($profile['address'] ?? '') !== '' ? $profile['address'] : null,
            'reach' => trim($profile['contact'] ?? '') !== '' ? $profile['contact'] : null,
            'privacyUrl' => is_string($privacy) && str_starts_with($privacy, 'https://') ? $privacy : null,
            'poweredBy' => $brand !== null ? $brand->name : 'Imagina Growth',
        ], $status)->withHeaders([
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline'; script-src 'nonce-{$nonce}'; connect-src 'self'; form-action 'self' https:; frame-ancestors 'self'; base-uri 'none'",
        ]);
    }

    /** Cómo se llama el negocio para sus clientes. */
    public static function business(Workspace $ws): string
    {
        $name = trim(BusinessProfile::for($ws)['name']);

        return $name !== '' ? $name : $ws->name;
    }

    /** No existe, es de otro negocio, no se ha mandado o borraron los datos de la persona: a todos se les dice lo mismo. */
    public function missing(?Workspace $ws): Response
    {
        return $this->respond('sales-quotes.missing', $ws, [], 404);
    }

    /**
     * Lo que va incluido; en una aceptada, también lo opcional que marcó.
     *
     * @param  Content  $content
     * @return list<array<string, mixed>>
     */
    private static function lines(array $content, bool $accepted): array
    {
        return array_values(array_map(fn (array $l): array => self::line($l, $content['currency']), array_filter($content['lines'], fn (array $l): bool => ! $l['optional'] || ($accepted && $l['chosen']))));
    }

    /**
     * Lo que puede agregar, con lo que de verdad cambia el total al marcarlo.
     *
     * @param  Content  $content
     * @return list<array<string, mixed>>
     */
    private static function options(array $content): array
    {
        return array_values(array_map(fn (array $l): array => self::line($l, $content['currency']) + [
            'chosen' => $l['chosen'],
            'change' => $l['change'] === null || BigDecimal::of($l['change'])->isZero() ? null : QuoteTexts::money($l['change'], $content['currency']),
        ], array_filter($content['lines'], fn (array $l): bool => $l['optional'])));
    }

    /**
     * @param  array<string, mixed>  $l
     * @return array<string, mixed>
     */
    private static function line(array $l, string $currency): array
    {
        $free = $l['amount'] !== null && BigDecimal::of($l['amount'])->isZero();
        $saved = $l['saved'] !== null && BigDecimal::of($l['saved'])->isPositive();
        $one = BigDecimal::of($l['quantity'])->isEqualTo(1) && ($l['unit'] ?? '') === '';

        return [
            'id' => $l['id'],
            'name' => $l['name'],
            'detail' => $l['detail'],
            // «3 × $85.000» solo cuando ayuda: uno solo ya dice cuánto vale.
            'quantity' => $one ? null : QuoteTexts::quantity($l['quantity'], $l['unit']),
            'price' => $one || $free || $l['price'] === null ? null : QuoteTexts::price($l['price'], $currency),
            // Sin precio no se puede mandar: solo se ve así en la vista previa del equipo.
            'amount' => match (true) {
                $l['amount'] === null => __('Por definir'), $free => null, default => QuoteTexts::money($l['amount'], $currency),
            },
            'before' => $saved ? QuoteTexts::money((string) BigDecimal::of((string) $l['amount'])->plus($l['saved']), $currency) : null,
            'saved' => $saved ? QuoteTexts::money($l['saved'], $currency) : null,
            'percent' => $saved && $l['discount_type'] === 'percent' && $l['discount'] !== null ? QuoteTexts::percent($l['discount']) : null,
        ];
    }

    /**
     * La cuenta, en el orden en que se lee.
     *
     * @param  Content  $content
     * @return array{rows: list<array{0: string, 1: string}>, saved: string|null, total: string, note: string|null, deposit: string|null, balance: string|null}
     */
    private static function account(array $content): array
    {
        $cash = fn (string $v): string => QuoteTexts::money($v, $content['currency']);
        $some = fn (string $v): bool => BigDecimal::of($v)->isPositive();
        $added = $content['taxes'] === 'added' && $some($content['tax']);
        $taxes = array_map(fn (array $t): array => [(string) __('Impuestos (:rate)', ['rate' => QuoteTexts::percent($t['rate'])]), $cash($t['amount'])], $content['tax_lines']);

        return [
            'rows' => $added ? [[(string) __('Subtotal'), $cash($content['subtotal'])], ...$taxes] : [],
            'saved' => $some($content['saved']) ? $cash($content['saved']) : null,
            'total' => $cash($content['total']),
            'note' => match (true) {
                $content['taxes'] !== 'included' => null,
                $some($content['tax']) => (string) __('Incluye :amount de impuestos.', ['amount' => $cash($content['tax'])]),
                default => (string) __('Impuestos incluidos.'),
            },
            // Un anticipo de todo es pagar todo: no hay «lo que falta».
            'deposit' => $some($content['deposit']) && $some($content['balance']) ? $cash($content['deposit']) : null,
            'balance' => $some($content['deposit']) && $some($content['balance']) ? $cash($content['balance']) : null,
        ];
    }

    /**
     * Cómo quedó aceptada: lo que se imprime y lo que se puede mostrar después.
     *
     * @return array<string, mixed>
     */
    private function accepted(SalesQuote $q, string $tz): array
    {
        return [
            'by' => $q->accepted_by,
            'name' => $q->accepted_name,
            'at' => $q->accepted_at !== null ? QuoteTexts::moment($q->accepted_at, $tz) : null,
            'drawn' => $q->signature_kind === 'drawn' && $q->signature !== null ? $q->signature : null,
            'typed' => $q->signature_kind === 'typed',
            // Por dónde comprobó el código, si se le pidió: `whatsapp` o `email`.
            'verified' => $q->verify && $q->accepted_by === 'contact' ? (SalesQuoteEvent::query()->where('quote_id', $q->id)->where('kind', 'accepted')->orderByDesc('id')->first()?->data['verified'] ?? null) : null,
            'mark' => $q->accepted_hash !== null ? strtoupper(implode(' ', str_split(substr($q->accepted_hash, 0, 16), 4))) : null,
        ];
    }

    /**
     * A quién se le dice por su nombre. En el chat de la web cualquiera puede escribir el correo de otra persona: mientras no compruebe quién
     * es (0.90.0, `ChatIdentity`), la página no dice de quién es esa ficha.
     */
    private static function known(SalesQuote $q): ?Contact
    {
        $contact = $q->contact_id !== null ? Contact::query()->find($q->contact_id) : null;
        $chat = $contact !== null && $q->conversation_id !== null ? Conversation::query()->find($q->conversation_id) : null;

        return $contact !== null && $chat !== null && ChatIdentity::asks($chat) && CheckPerson::isSomeone($contact) && ! CheckPerson::metHere($contact, $chat) ? null : $contact;
    }

    /**
     * Qué cambió desde la última vez que la abrió, si no ha visto esta versión.
     *
     * @param  Content  $now
     * @return list<string>
     */
    private static function sinceLast(SalesQuote $q, array $now, string $tz): array
    {
        $seen = $q->version > 1 ? SalesQuoteEvent::query()->where('quote_id', $q->id)->where('kind', 'viewed')->max('version') : null;
        $was = $seen !== null && (int) $seen < $q->version ? QuoteContent::atVersion($q, (int) $seen) : null;

        return $was !== null ? QuoteTexts::changes(QuoteContent::changes($was, QuoteContent::of($q)), $now['currency'], $tz) : [];
    }

    private static function askedToday(SalesQuote $q, string $what, string $tz): bool
    {
        return SalesQuoteEvent::query()->where('quote_id', $q->id)->where('kind', 'asked')->where('version', $q->version)->where('data->what', $what)
            ->where('created_at', '>=', CarbonImmutable::now($tz)->startOfDay()->utc())->exists();
    }
}
