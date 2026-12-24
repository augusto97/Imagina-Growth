<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Http\Panel;

use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\Panel\QuoteAccess;
use App\Domain\SalesQuotes\Panel\QuotePresenter;
use App\Domain\SalesQuotes\Panel\QuoteTarget;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteContent;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Hacer y cambiar una cotización desde el panel (0.92.0, docs/diseno/venta-en-el-chat.md §2.1). El editor guarda solo mientras es un borrador;
 * en una que el cliente ya tiene, antes de guardar pide aquí qué va a ver distinto (`compare`). Los cambios los hace `QuoteDesk`; mandarla,
 * `QuoteSendController`.
 */
final class QuoteController
{
    /** Hasta cuándo se ofrece seguir con el borrador que quedó a medias. */
    private const DRAFT_DAYS = 14;

    /** Cuántas plantillas se ofrecen. */
    private const TEMPLATES = 60;

    public function __construct(private readonly CurrentWorkspace $current, private readonly QuoteDesk $desk, private readonly QuotePresenter $show) {}

    /** GET sales-quotes/start?chat=|lead=|contact= — para quién es, con qué empieza, las plantillas y el borrador que quedó a medias. */
    public function start(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $for = QuoteTarget::from($request);
        $draft = QuoteAccess::visible()->where('contact_id', $for->contact->id)->where('status', 'draft')->where('created_by', QuoteAccess::userId())
            ->where('updated_at', '>=', now()->subDays(self::DRAFT_DAYS))->orderByDesc('updated_at')->first();
        $templates = $this->savedTemplates();
        $rows = $this->show->rows([...$templates, ...($draft !== null ? [$draft] : [])]);

        return response()->json([
            'person' => ['id' => $for->contact->publicId(), 'name' => $for->contact->displayName() !== '' ? $for->contact->displayName() : null],
            'chat' => $for->chat !== null ? ['id' => $for->chat->publicId()] : null,
            'lead' => $for->lead !== null ? ['id' => $for->lead->publicId(), 'service' => $for->lead->service] : null,
            'currency' => strtoupper($this->current->get()->currency ?: 'COP'),
            'defaults' => QuoteSettings::start($this->current->get()),
            'templates' => array_slice($rows, 0, count($templates)),
            'draft' => $draft !== null ? $rows[count($templates)] : null,
        ]);
    }

    /** GET sales-quotes/templates — las del negocio, la última que se cambió primero. */
    public function templates(): JsonResponse
    {
        Gate::authorize('ws.useLeads');

        return response()->json(['data' => $this->show->rows($this->savedTemplates())]);
    }

    /**
     * POST sales-quotes {chat|lead|contact, client_id, …lo que se escribió}: un borrador. Con `from`, igual a otra cotización o a una
     * plantilla. Con `template`, queda como plantilla con ese `title`, sin ninguna persona.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['client_id' => ['required', 'uuid'], 'from' => ['nullable', 'string', 'max:40'], 'template' => ['sometimes', 'boolean'],
            'title' => ['required_if:template,true', 'nullable', 'string', 'max:120']], ['title.required_if' => __('Ponle un nombre a la plantilla.')]);
        $template = (bool) ($data['template'] ?? false);
        $for = $template ? null : QuoteTarget::from($request);
        $with = [$for?->contact, $for?->chat, $for?->lead, $for->via ?? 'contact', QuoteAccess::userId(), $data['client_id'], $template];

        return $this->answer(function () use ($request, $data, $with, $template): SalesQuote {
            if (! isset($data['from'])) {
                return $this->desk->create(QuoteInput::from($request->all() + QuoteSettings::start($this->current->get())), ...$with);
            }
            $copy = $this->desk->duplicate(QuoteAccess::find($data['from']), ...$with);

            return $template && $copy->title !== $data['title'] ? $this->desk->change($copy, QuoteInput::from(['title' => $data['title']] + QuoteInput::of($copy)), $copy->revision) : $copy;
        }, 201);
    }

    public function show(string $quote): JsonResponse
    {
        return $this->answer(fn (): SalesQuote => QuoteAccess::find($quote));
    }

    /**
     * PUT sales-quotes/{quote} {revision, …todo lo que se escribió}. Si otra persona la cambió desde esa revisión, 409 con cómo quedó y con lo
     * que cambiaría si se deja lo que se está guardando.
     */
    public function update(Request $request, string $quote): JsonResponse
    {
        $model = QuoteAccess::change($quote);
        $revision = (int) $request->validate(['revision' => ['required', 'integer']])['revision'];
        $input = QuoteInput::from($request->all());
        try {
            return $this->present($this->desk->change($model, $input, $revision, QuoteAccess::userId()));
        } catch (QuoteRefused $e) {
            $now = QuoteAccess::find($quote);

            return $this->refused($e, $e->reason === 'conflict' ? ['quote' => $this->show->detail($this->current->get(), $now), 'changes' => rescue(fn () => $this->changes($now, $input), [], false)] : []);
        }
    }

    /** POST sales-quotes/{quote}/compare {…lo que se escribió} — qué va a ver distinto el cliente, sin guardar nada. */
    public function compare(Request $request, string $quote): JsonResponse
    {
        $model = QuoteAccess::change($quote);
        try {
            return response()->json(['changes' => $this->changes($model, QuoteInput::from($request->all()))]);
        } catch (QuoteRefused $e) {
            return $this->refused($e);
        }
    }

    public function destroy(string $quote): JsonResponse
    {
        $model = QuoteAccess::change($quote);
        try {
            $this->desk->delete($model, QuoteAccess::userId());
        } catch (QuoteRefused $e) {
            return $this->refused($e);
        }

        return response()->json(['ok' => true]);
    }

    /** POST sales-quotes/{quote}/renew {until} */
    public function renew(Request $request, string $quote): JsonResponse
    {
        $data = $request->validate(['until' => ['required', 'date_format:Y-m-d']], ['until' => __('Elige hasta qué día vale: entre hoy y dentro de un año.')]);

        return $this->answer(fn (): SalesQuote => $this->desk->renew(QuoteAccess::find($quote), $data['until'], QuoteAccess::userId()));
    }

    /** POST sales-quotes/{quote}/accept {chosen?} — el sí que le dijeron por fuera de la página. */
    public function accept(Request $request, string $quote): JsonResponse
    {
        $data = $request->validate(['chosen' => ['nullable', 'array', 'max:'.QuoteInput::MAX_LINES], 'chosen.*' => ['string', 'max:40']]);
        /** @var list<string>|null $chosen */
        $chosen = isset($data['chosen']) ? array_values($data['chosen']) : null;

        return $this->answer(fn (): SalesQuote => $this->desk->accept(QuoteAccess::find($quote), QuoteAcceptance::staff(QuoteAccess::userId(), $chosen)));
    }

    /** POST sales-quotes/{quote}/decline {reason?, note?} — el no que le dijeron por fuera de la página. */
    public function decline(Request $request, string $quote): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:40'], 'note' => ['nullable', 'string', 'max:500']]);
        // La lista del embudo: la que ya usa el equipo al perder un lead.
        if (isset($data['reason']) && ! isset(LostReasons::for($this->current->id())->live()[$data['reason']])) {
            throw ValidationException::withMessages(['reason' => __('Ese motivo ya no está en tu lista: elige otro.')]);
        }

        return $this->answer(fn (): SalesQuote => $this->desk->decline(QuoteAccess::find($quote), 'staff', $data['reason'] ?? null, $data['note'] ?? null, QuoteAccess::userId()));
    }

    /** POST sales-quotes/{quote}/cancel — la retira: su enlace dice que ya no está. */
    public function cancel(string $quote): JsonResponse
    {
        return $this->answer(fn (): SalesQuote => $this->desk->cancel(QuoteAccess::find($quote), QuoteAccess::userId()));
    }

    /**
     * Lo que cambia para el cliente entre como está y como quedaría, en palabras. Lo hace `QuoteDesk` de verdad y se devuelve: así dice lo mismo
     * que cuando se guarda, también por qué no se podría.
     *
     * @return list<string>
     *
     * @throws QuoteRefused
     */
    private function changes(SalesQuote $quote, QuoteInput $input): array
    {
        $before = QuoteContent::of($quote);
        DB::beginTransaction();
        try {
            $after = QuoteContent::of($this->desk->change($quote, $input, $quote->revision));
        } finally {
            DB::rollBack();
        }

        return QuoteTexts::changes(QuoteContent::changes($before, $after), $quote->currency, QuoteDesk::timezoneOf($this->current->get()));
    }

    /** @return list<SalesQuote> */
    private function savedTemplates(): array
    {
        return array_values(SalesQuote::query()->where('is_template', true)->orderByDesc('updated_at')->limit(self::TEMPLATES)->get()->all());
    }

    /** @param callable(): SalesQuote $do */
    private function answer(callable $do, int $status = 200): JsonResponse
    {
        try {
            return $this->present($do(), $status);
        } catch (QuoteRefused $e) {
            return $this->refused($e);
        }
    }

    private function present(SalesQuote $quote, int $status = 200): JsonResponse
    {
        return response()->json(['quote' => $this->show->detail($this->current->get(), $quote)], $status);
    }

    /** @param array<string, mixed> $more */
    private function refused(QuoteRefused $e, array $more = []): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason] + $more, $e->reason === 'conflict' ? 409 : 422);
    }
}
