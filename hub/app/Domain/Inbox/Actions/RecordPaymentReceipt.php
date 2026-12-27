<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\BankNotices\Matching\PaymentMatcher;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Templates\Liquid\TemplateFilters;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Llegó un comprobante de pago (0.16.0, inteligencia.md §6.13): la IA lo vio en una foto o un PDF, pero **nunca** lo da
 * por bueno. Deja una nota en el chat con lo visible (monto, banco, referencia), el evento `payment_receipt` en la
 * historia y un aviso propio «Llegó un comprobante de pago» (`inbox.payment_receipt`, grupo conversaciones, por «Mis
 * avisos») a quien atiende el chat o, sin dueño, a quienes ven todo: también con «avisar al concretar» apagado, porque
 * verificar un pago es del equipo. Una vez por mensaje.
 */
final class RecordPaymentReceipt
{
    /** @return bool si lo registró (false: ya estaba, no es un comprobante o el mensaje no tiene chat) */
    public function handle(Message $message): bool
    {
        $vision = MediaUnderstanding::state($message, MediaUnderstanding::VISION);
        if (($vision['status'] ?? null) !== 'done' || ($vision['kind'] ?? null) !== 'payment_receipt' || $message->conversation_id === null) {
            return false;
        }
        $conversation = Conversation::query()->find($message->conversation_id);
        $workspace = Workspace::query()->find($message->workspace_id);
        if ($conversation === null || $workspace === null) {
            return false;
        }
        $messageRef = $message->publicId();
        $already = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'payment_receipt')
            ->where('created_at', '>=', now()->subDays(2))->get()
            ->contains(fn (ConversationEvent $e) => ($e->data['message'] ?? null) === $messageRef);
        if ($already) {
            return false;
        }

        $receipt = is_array($vision['receipt'] ?? null) ? $vision['receipt'] : [];
        $amount = self::amountLabel($receipt, $workspace);
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'payment_receipt', 'ai', array_filter([
            'message' => $messageRef,
            'amount' => $receipt['amount'] ?? null,
            'currency' => $receipt['currency'] ?? null,
        ]));
        ConversationNote::query()->create([
            'workspace_id' => $conversation->workspace_id,
            'conversation_id' => $conversation->id,
            'user_id' => null,
            'body' => self::noteBody($receipt, $amount),
        ]);
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'note', $conversation->assignee_id));

        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        if ($contact !== null && ! ContactRelationship::alerts($contact->relationship)) {
            return true;
        }
        $targets = InboxAlerts::targets($workspace, $conversation->assignee_id, $conversation->team_id);
        if ($targets !== []) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'inbox.payment_receipt', group: 'conversations', title: __(':name mandó un comprobante de pago', ['name' => ChatPreview::name($conversation)]),
                body: $amount !== null
                    ? ($contact !== null && PaymentMatcher::arrivedFrom($contact) ? __('Tu banco también avisó un pago de :amount. Confírmalo desde el chat.', ['amount' => $amount]) : __('Por :amount, según la imagen. La IA no lo confirma: revísalo antes de despachar.', ['amount' => $amount]))
                    : __('La IA no lo confirma: revísalo antes de despachar.'),
                path: 'bandeja/'.$conversation->publicId(),
                dedupe: 'message:'.$message->id.':receipt', subjectType: 'conversation', subjectId: $conversation->id,
                userIds: array_values($targets), contactId: $conversation->contact_id, privateBody: true,
            ));
        }

        return true;
    }

    /**
     * El monto como se pinta («$ 85.000»), con la moneda del comprobante o, si no se vio, la del negocio.
     *
     * @param  array<string, mixed>  $receipt
     */
    public static function amountLabel(array $receipt, Workspace $workspace): ?string
    {
        $amount = $receipt['amount'] ?? null;
        if (! is_string($amount) || $amount === '' || ! is_numeric($amount)) {
            return null;
        }
        $currency = is_string($receipt['currency'] ?? null) && $receipt['currency'] !== '' ? $receipt['currency'] : $workspace->currency;

        return TemplateFilters::money((float) $amount, $currency, $workspace->locale ?: 'es-CO');
    }

    /**
     * Lo que dice la nota del chat. Con lo mismo se reconoce esa nota si después se borra el comprobante (`FileTraces`, 0.88.0).
     *
     * @param  array<string, mixed>  $receipt
     */
    public static function noteBody(array $receipt, ?string $amount): string
    {
        $parts = array_values(array_filter([
            $amount,
            is_string($receipt['bank'] ?? null) ? $receipt['bank'] : null,
            is_string($receipt['reference'] ?? null) ? (string) __('ref. :ref', ['ref' => $receipt['reference']]) : null,
            is_string($receipt['date'] ?? null) ? $receipt['date'] : null,
        ]));

        return trim(__('Llegó un comprobante de pago').($parts !== [] ? ': '.implode(' · ', $parts) : '').'. '
            .__('La IA solo lee lo que se ve en la imagen y no lo confirma: verifícalo en tu banco antes de despachar.'));
    }
}
