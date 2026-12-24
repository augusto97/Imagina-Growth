<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Http\Panel;

use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Panel\QuoteAccess;
use App\Domain\SalesQuotes\Panel\QuotePresenter;
use App\Domain\SalesQuotes\Send\QuoteMessenger;
use App\Domain\SalesQuotes\Send\QuoteNotSent;
use App\Domain\SalesQuotes\Send\QuoteRoute;
use App\Domain\SalesQuotes\Send\QuoteTemplate;
use App\Domain\SalesQuotes\Send\QuoteWords;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mandar una cotización y recordarla (0.92.0, docs/diseno/venta-en-el-chat.md §2.2 y §2.4). `route` dice por dónde sale y con qué texto; el panel lo muestra
 * antes y devuelve el camino que se eligió. Lo hace `QuoteMessenger`.
 */
final class QuoteSendController
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly QuoteMessenger $messenger,
        private readonly QuotePresenter $show,
        private readonly QuoteTemplate $template,
        private readonly DriverRegistry $drivers,
    ) {}

    /** GET sales-quotes/{quote}/route?for=send|remind */
    public function route(Request $request, string $quote): JsonResponse
    {
        $model = QuoteAccess::find($quote);
        $for = $request->query('for') === 'remind' ? 'remind' : 'send';
        try {
            QuoteMessenger::check($model, $for);
        } catch (QuoteRefused $e) {
            return $this->refused($e);
        }

        return response()->json($this->routes($model, $for));
    }

    /** POST sales-quotes/{quote}/send {way, client_id, text?} */
    public function send(Request $request, string $quote): JsonResponse
    {
        return $this->out($request, QuoteAccess::find($quote), 'send');
    }

    /** POST sales-quotes/{quote}/remind {way, client_id, text?} */
    public function remind(Request $request, string $quote): JsonResponse
    {
        return $this->out($request, QuoteAccess::find($quote), 'remind');
    }

    /** POST sales-quotes/{quote}/link — copiar el enlace: la primera vez queda mandada. */
    public function link(string $quote): JsonResponse
    {
        $model = QuoteAccess::find($quote);
        try {
            $model = $this->messenger->link($model, QuoteAccess::userId());
        } catch (QuoteRefused $e) {
            return $this->refused($e);
        }

        return response()->json(['url' => QuoteLink::url($this->current->get(), $model), 'quote' => $this->show->detail($this->current->get(), $model)]);
    }

    /** @param 'send'|'remind' $for */
    private function out(Request $request, SalesQuote $quote, string $for): JsonResponse
    {
        $data = $request->validate(['way' => ['required', 'string', 'max:80'], 'client_id' => ['required', 'uuid'], 'text' => ['nullable', 'string', 'max:'.QuoteWords::MAX]], [
            'way' => __('Elige por dónde se la mandas.'),
            'text' => __('El mensaje es muy largo: déjalo en :max letras. El detalle ya va en la cotización.', ['max' => QuoteWords::MAX]),
        ]);
        $text = trim((string) ($data['text'] ?? ''));
        try {
            $sent = $this->messenger->send($quote, $for, $data['way'], $text !== '' ? $text : null, $data['client_id'], QuoteAccess::userId(), QuoteAccess::seesAll());
        } catch (QuoteRefused $e) {
            return $this->refused($e);
        } catch (QuoteNotSent $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason] + ($e->reason === 'way' ? ['route' => $this->routes(QuoteAccess::find($quote->publicId()), $for)] : []), $e->reason === 'way' ? 409 : 422);
        }

        return response()->json(['via' => $sent['via'], 'quote' => $this->show->detail($this->current->get(), $sent['quote'])], $sent['repeated'] ? 200 : 201);
    }

    /**
     * @param  'send'|'remind'  $for
     * @return array{ways: list<array<string, mixed>>, missing: list<array{what: string}>, template: array<string, mixed>|null, url: string|null}
     */
    private function routes(SalesQuote $quote, string $for): array
    {
        $ws = $this->current->get();
        [$ways, $missing] = $this->messenger->routes($quote, QuoteAccess::userId(), QuoteAccess::seesAll());
        $contact = $quote->contact_id !== null ? Contact::query()->find($quote->contact_id) : null;
        $text = $contact !== null ? WorkspaceLocale::run($ws, fn (): string => QuoteWords::message($ws, $quote, $contact, $for)) : '';

        return [
            'ways' => $contact === null ? [] : array_map(fn (QuoteRoute $r): array => [
                'key' => $r->key(),
                'via' => $r->via,
                'channel' => $r->channel()->value,
                'to' => match ($r->channel()) {
                    Channel::Email => ContactAccess::email($contact->email),
                    Channel::WhatsApp => ContactAccess::phone($contact->phone),
                    default => null,
                },
                'account' => $r->via === 'email' ? null : $r->account->display_name,
                'button' => $this->button($r),
                'editable' => $r->via !== 'template',
                'text' => $r->via === 'template' ? $this->template->preview($ws, $quote, $contact, $r) : $text,
                'subject' => $r->via === 'email' ? WorkspaceLocale::run($ws, fn (): string => QuoteWords::subject($quote)) : null,
            ], $ways),
            'missing' => array_map(fn (string $what): array => ['what' => $what], $missing),
            'template' => in_array('template', $missing, true) ? QuoteTemplate::status($ws) : null,
            'url' => $quote->sent_at !== null ? QuoteLink::url($ws, $quote) : null,
        ];
    }

    /** ¿Le llega con un botón? Si no, va el enlace escrito. */
    private function button(QuoteRoute $route): bool
    {
        if ($route->channel() !== Channel::WhatsApp) {
            return $route->via === 'email';
        }
        $caps = $this->drivers->capabilitiesOf($route->account);

        return $route->via === 'template' || ($caps->official && $caps->buttons);
    }

    private function refused(QuoteRefused $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
    }
}
