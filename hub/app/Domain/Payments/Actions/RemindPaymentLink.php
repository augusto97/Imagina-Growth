<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Support\MoneyReminder;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * «Recordar» un cobro pendiente desde «Cobros» (0.81.0): le vuelve a mandar el enlace por su chat, una vez por enlace y por
 * día del negocio. Lo decide `SendPolicy::reminder`: no sale a quien se dio de baja, fuera del horario legal ni con la
 * ventana de Meta cerrada. Es un mensaje suelto: no apaga la IA del chat ni da por respondido lo que el cliente esperaba.
 */
final class RemindPaymentLink
{
    public const NOT_PENDING = 'not_pending';

    public const TODAY = 'already_today';

    public const IN_PROCESS = 'in_process';

    public const PAID_PART = 'paid_part';

    public const NO_CHAT = 'no_chat';

    public function __construct(private readonly SendPolicy $policy, private readonly OrderChat $chat, private readonly RecordAuditLog $audit) {}

    /** Por qué este enlace no se puede recordar ahora, sin mirar el chat; null si se puede intentar. */
    public static function blocked(PaymentLink $link, string $timezone): ?string
    {
        return match (true) {
            ! $link->isPending() || $link->url === null || $link->contact_id === null || $link->expires_at?->isPast() === true => self::NOT_PENDING,
            // También si ya lo revisaron: el texto pide el valor completo y esa persona ya puso una parte.
            $link->review_reason !== null || $link->received_amount !== null => self::PAID_PART,
            $link->processing_at !== null => self::IN_PROCESS,
            self::isToday($link->reminded_at, $timezone) => self::TODAY,
            default => null,
        };
    }

    public function handle(Workspace $workspace, PaymentLink $link, ?Conversation $conversation, string $userId): DispatchResult
    {
        // Dos personas del equipo a la vez, o una de ellas y una automatización: sale uno solo.
        $result = Cache::lock(MoneyReminder::lock($workspace->id, 'payment_links', $link->id), 30)->block(10, function () use ($workspace, $link, $conversation, $userId): DispatchResult {
            $link->refresh();
            $timezone = (string) ($workspace->timezone ?: 'America/Bogota');
            if (($why = self::blocked($link, $timezone)) !== null) {
                return DispatchResult::denied($why);
            }
            $contact = Contact::query()->find($link->contact_id);
            $account = $conversation !== null ? ChannelAccount::query()->find($conversation->channel_account_id) : null;
            if ($conversation === null || $contact === null || $account === null) {
                return DispatchResult::denied(self::NO_CHAT);
            }
            $answering = $conversation->last_inbound_at?->gt(now()->subDay()) === true;
            $request = new PolicyRequest($workspace, $contact, $account->channel, MessageKind::Service, 'inbox', $account);
            $decision = $this->policy->reminder($request, $answering, reserve: true);
            if (! $decision->allowed()) {
                return $decision->deferred() && $decision->until !== null
                    ? DispatchResult::deferred($decision->until, (string) $decision->reason) : DispatchResult::denied((string) $decision->reason);
            }
            $reservedAt = CarbonImmutable::now();
            $waiting = $conversation->awaiting_since;
            $sent = $this->chat->say($conversation, self::text($link), null, 'pyl:'.$link->id.':remind:'.now($timezone)->format('Ymd'), $userId);
            if (! $sent->sent()) {
                if (! $answering) {
                    $this->policy->release($request->as(MessageKind::Marketing), $reservedAt);
                }

                return $sent;
            }
            $link->forceFill(['reminded_at' => now()])->save();
            if ($waiting !== null) {
                $conversation->forceFill(['awaiting_since' => $waiting])->save();
            }
            if ($sent->messageId !== null) {
                SendInboxMessage::markSell($sent->messageId, ['kind' => 'charge', 'link' => $link->id]);
            }

            return $sent;
        });
        if ($result->sent()) {
            $this->audit->handle('payments.link_reminded', $link, [
                'link' => $link->publicId(), 'provider' => $link->provider, 'amount' => Decimal::of((string) $link->amount), 'currency' => $link->currency,
            ], $workspace->id, null, $userId);
        }

        return $result;
    }

    public static function text(PaymentLink $link): string
    {
        $vars = ['concept' => $link->concept, 'amount' => OrderActions::money((string) $link->amount, $link->currency)];

        // El de una cita (0.82.0) ya dice «Anticipo · …» o «Saldo · …» en el concepto.
        return ($link->kind === 'deposit' && $link->booking_id === null
            ? __('Te recuerdo el anticipo de :concept (:amount). Lo puedes pagar aquí:', $vars)
            : __('Te recuerdo el pago de :concept (:amount). Lo puedes hacer aquí:', $vars))."\n".$link->url;
    }

    private static function isToday(?CarbonInterface $at, string $timezone): bool
    {
        return $at !== null && $at->copy()->setTimezone($timezone)->isSameDay(now($timezone));
    }
}
