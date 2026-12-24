<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Chat;

use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Support\TeamApproval;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteInput;

/**
 * La cotización que la IA manda sola en esta respuesta (0.92.0). Su enlace ya va en el texto, pero **se da por mandada justo antes de que
 * salga**: si la respuesta no sale (la persona escribió otra cosa, alguien tomó el chat, un tema delicado), queda en borrador y nadie
 * aparece con una cotización que nunca recibió.
 */
final class ReadyQuote
{
    private bool $sent = false;

    /** @param QuoteInput|null $change lo nuevo, si es la que ya tiene con algo cambiado */
    public function __construct(private readonly SalesQuote $quote, private readonly ?QuoteInput $change, private readonly Conversation $chat, public readonly string $url) {}

    /** ¿La respuesta lleva su enlace? Si la despedida al pasar el chat no lo lleva, la manda quien sigue. */
    public function isIn(string $text): bool
    {
        return str_contains($text, $this->url);
    }

    /** ¿Quedó mandada? Si mientras tanto alguien la cambió, la retiró o la aceptó, el mensaje no sale. */
    public function send(): bool
    {
        $desk = app(QuoteDesk::class);
        try {
            $this->change !== null ? $desk->change($this->quote, $this->change, $this->quote->revision) : $desk->sent($this->quote, QuoteRunner::channel($this->chat));
        } catch (QuoteRefused $e) {
            report($e);

            return false;
        }
        $this->sent = true;
        // Si el equipo todavía revisaba esa misma, con otras cosas o cantidades, ya no hace falta: esta es la que quiso.
        foreach (TeamQuestions::pending($this->chat->id) as $q) {
            $values = $q->isApproval() && OwnThings::keyOf((string) ($q->proposal['key'] ?? '')) === OwnThings::QUOTE ? (array) ($q->proposal['values'] ?? []) : [];
            if ($values !== [] && QuoteOrder::share((array) ($values['data']['lines'] ?? []), $this->change->lines ?? QuoteInput::of($this->quote)['lines'])) {
                TeamApproval::calledOff($this->chat, OwnThings::QUOTE, ['key' => $values['key'] ?? null]);
            }
        }

        return true;
    }

    /** Lo que quedó por hacer con ella, para quien sigue con el chat; null si ya le llegó. */
    public function left(): ?string
    {
        return match (true) {
            $this->sent => null,
            $this->change !== null => (string) __('Quería cambiar su :quote y no alcanzó a quedar: ábrela para ajustarla.', ['quote' => mb_lcfirst(QuoteTexts::numbered($this->quote))]),
            default => (string) __('Quedó lista en borrador una cotización por :total: revísala y mándala.', ['total' => QuoteTexts::money($this->quote->total, $this->quote->currency)]),
        };
    }
}
