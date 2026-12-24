<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Chat;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Flows\Support\PurchaseSinceTrigger;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\ProviderMessages;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Los botones de los recordatorios de «Cotización sin respuesta» (la 22, 0.92.0, docs/diseno/venta-en-el-chat.md §2.4). Ese mensaje no lleva el
 * enlace: quien toca «Quiero seguir» o «Mantenerla» lo recibe enseguida, para aceptarla sin esperar a nadie, y «Por ahora no» es la misma
 * respuesta que en la página. «Tengo una pregunta» la atiende el agente o el equipo, igual que los botones de una cotización que no es de aquí
 * (las del cotizador de la web) o que el negocio ya retiró.
 *
 * El agente y las respuestas automáticas del chat no contestan encima (`handles`). Corre en la cola `default`, fuera del webhook.
 */
final class QuoteButtonReply implements ShouldQueue
{
    use InteractsWithQueue;

    /** «Quiero seguir» y «Mantenerla». */
    private const YES = ['quote_accept', 'quote_keep'];

    /** «Por ahora no». */
    private const NO = 'quote_decline';

    public string $queue = 'default';

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(private readonly CurrentWorkspace $current, private readonly QuoteDesk $desk, private readonly OrderChat $chat) {}

    /** Solo el toque de un botón. */
    public function shouldQueue(InboundMessageReceived $event): bool
    {
        return ! $event->optedOutByKeyword && $event->conversationId !== null && ($event->hints === null || $event->hints->button);
    }

    public function handle(InboundMessageReceived $event): void
    {
        $ws = $this->shouldQueue($event) ? Workspace::query()->find($event->workspaceId) : null;
        if ($ws !== null) {
            $this->current->run($ws, fn () => PublicBooking::run($ws, fn () => $this->answer($ws, $event)));
        }
    }

    /** ¿Ese mensaje lo contestamos aquí? Corre con el espacio de trabajo activo; con cualquier otro botón no consulta nada. */
    public static function handles(Message $inbound): bool
    {
        return self::quoteOf($inbound) !== null;
    }

    private function answer(Workspace $ws, InboundMessageReceived $event): void
    {
        $message = Message::query()->find($event->messageId);
        $chat = Conversation::query()->find($event->conversationId);
        $quote = $message !== null ? self::quoteOf($message) : null;
        if ($message === null || $chat === null || $quote === null) {
            return;
        }
        $no = self::button($message) === self::NO;
        if ($no && $quote->status !== 'accepted') {
            try {
                $quote = $this->desk->decline($quote, 'contact');
            } catch (QuoteRefused) {
                return; // la aceptó o el negocio la retiró en este momento: contestar «gracias por contarnos» sería falso
            }
        }
        // Con otro asistente en el chat Meta no deja escribirle ahí: la atiende quien lo ve.
        if (! OtherAssistant::waiting($message)) {
            $this->chat->say($chat, self::text($ws, $quote, $no), null, 'sqt:'.$quote->id.':button:'.$message->id, 'auto');
        }
    }

    private static function text(Workspace $ws, SalesQuote $q, bool $no): string
    {
        $tz = $ws->timezone ?: 'America/Bogota';

        return (string) match (true) {
            $q->status === 'accepted' => __('Esa cotización ya la aceptaste, ¡gracias! Aquí la puedes ver: :url', ['url' => QuoteLink::url($ws, $q)]),
            $no => __('Listo, gracias por contarnos. Si cambias de idea, aquí la tienes: :url', ['url' => QuoteLink::url($ws, $q)]),
            $q->lapsed() => __('Esa cotización ya venció. Ábrela y pide que la actualicemos: :url', ['url' => QuoteLink::url($ws, $q)]),
            $q->expires_at === null => __('¡Qué bien! Aquí la revisas y la aceptas: :url', ['url' => QuoteLink::url($ws, $q)]),
            default => __('¡Qué bien! Vale hasta el :day. Aquí la revisas y la aceptas: :url', ['day' => QuoteTexts::day($q->expires_at, $tz), 'url' => QuoteLink::url($ws, $q)]),
        };
    }

    /** La cotización del recordatorio que tocó, si es de esta persona y todavía hay algo que contestarle. */
    private static function quoteOf(Message $message): ?SalesQuote
    {
        $button = self::button($message);
        if ($message->direction !== 'in' || $message->contact_id === null || $message->channel_account_id === null || ! in_array($button, [...self::YES, self::NO], true)) {
            return null;
        }
        $context = ((array) $message->payload)['context_id'] ?? null;
        $columns = ['id', 'direction', 'source_type', 'idempotency_key'];
        // En un número no oficial los botones salen como una lista numerada, y la respuesta no siempre dice a qué mensaje contesta: vale el último.
        $sent = is_string($context) && $context !== '' ? ProviderMessages::find($message->channel_account_id, $context, $message->contact_id, $columns)
            : Message::query()->where('contact_id', $message->contact_id)->where('channel_account_id', $message->channel_account_id)->where('direction', 'out')->where('source_type', 'flow')
                ->orderByDesc('id')->first($columns);
        $run = $sent !== null && $sent->direction === 'out' ? PurchaseSinceTrigger::run($sent) : null;
        $id = ((array) (((array) $run?->context)['props'] ?? []))['quote_id'] ?? null;
        $quote = is_string($id) && str_starts_with($id, SalesQuote::ID_PREFIX.'_') ? SalesQuote::findByPublicId($id) : null;

        return $quote !== null && $quote->contact_id === $message->contact_id && ! in_array($quote->status, ['draft', 'cancelled'], true) ? $quote : null;
    }

    private static function button(Message $message): ?string
    {
        $button = ((array) $message->payload)['button_payload'] ?? null;

        return is_string($button) ? $button : null;
    }
}
