<?php

declare(strict_types=1);

namespace Tests\Feature\BankNotices\Support;

use App\Domain\BankNotices\Matching\Candidate;
use App\Domain\BankNotices\Matching\PaymentMatcher;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\DnsResolver;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Sites\Models\Site;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Email;
use Tests\Feature\Messaging\Support\MailboxFixtures;
use Tests\Feature\Messaging\Support\MailKeys;

/**
 * Un banco inventado que avisa por correo los pagos de Pinturas La 14 (0.96.0). Firma como `banco.example`; `otro-banco.example` también firma lo suyo.
 */
trait BankNoticeFixtures
{
    use MailboxFixtures;

    public const BANK = 'Banco de Ejemplo <avisos@banco.example>';

    private int $notices = 0;

    private int $people = 0;

    public ?Site $shop = null;

    public function setUpBank(string $currency = 'COP', string $timezone = 'America/Bogota'): void
    {
        $this->setUpMailbox();
        $this->ws->forceFill(['currency' => $currency, 'timezone' => $timezone])->save();
        ($this->in)(fn () => $this->box->forceFill(['bank_notices' => true])->save());
        app()->instance(DnsResolver::class, new class extends DnsResolver
        {
            public function txt(string $name): array
            {
                return in_array($name, ['s1._domainkey.banco.example', 's1._domainkey.otro-banco.example', 's1._domainkey.banc0.example'], true) ? [MailKeys::record()] : [];
            }
        });
    }

    public static function noticeText(string $name = 'ANA GOMEZ R', string $amount = '$120.000,00', ?string $ref = null, string $what = 'Recibiste una transferencia en tu cuenta terminada en *4821.', ?string $at = null): string
    {
        $at ??= now('America/Bogota')->format('d/m/Y H:i');

        return "Hola, PINTURAS LA 14\n\n{$what}\n\nValor  {$amount}\nDe  {$name}\nFecha y hora  {$at}\nReferencia  ".($ref ?? 'M'.random_int(1_000_000, 9_999_999));
    }

    /**
     * Un aviso entero, como llega.
     *
     * @param  string|null  $signer  quién lo firma; null, nadie
     */
    public function notice(string $text, string $subject = 'Recibiste una transferencia', ?string $signer = 'banco.example', string $from = self::BANK, string $to = 'ventas@tienda.co', ?string $id = null): string
    {
        $email = (new Email)->from(Address::create($from))->to($to)->subject($subject)->text($text)->date(now()->toImmutable());
        $email->getHeaders()->addIdHeader('Message-ID', $id ?? 'n'.(++$this->notices).'@banco.example');

        return ($signer !== null ? (new DkimSigner(MailKeys::private(), $signer, 's1'))->sign($email) : $email)->toString();
    }

    /** Llega un aviso y queda el pago (o null si no quedó ninguno). */
    public function bank(string $raw, ?InboundMailbox $box = null): ?BankPayment
    {
        $emails = app(ReceiveEmail::class)->accept($raw, [Mailboxes::address($box ?? $this->box)], false, false);

        return isset($emails[0]) ? BankPayment::withoutWorkspaceScope()->where('mail_key', $emails[0]->mail_key)->first() : throw new RuntimeException('El correo no era para ningún buzón.');
    }

    /** @return array{0: int, 1: int} de qué palabra a cuál está ese texto en el aviso */
    public function at(BankPayment $payment, string $said): array
    {
        $lines = $this->actingAs($this->owner)->getJson("{$this->api}/bank-notices/payments/{$payment->publicId()}/words")->assertOk()->json('data.lines');
        foreach (array_reverse($lines) as $line) {
            foreach ($line as $n => $word) {
                $text = '';
                for ($i = $n; isset($line[$i]); $i++) {
                    $text .= ($i > $n && $line[$i]['spaced'] ? ' ' : '').$line[$i]['text'];
                    if ($text === $said) {
                        return [$word['i'], $line[$i]['i']];
                    }
                }
            }
        }
        throw new RuntimeException("«{$said}» no está en el aviso.");
    }

    /** @param array<string, string> $said qué texto es cada dato */
    public function teach(BankPayment $payment, array $said, ?string $value = null, string $do = 'teach'): TestResponse
    {
        return $this->actingAs($this->owner)->postJson("{$this->api}/bank-notices/payments/{$payment->publicId()}/{$do}", array_filter(['fields' => array_map(fn (string $s): array => $this->at($payment, $s), $said), 'value' => $value]));
    }

    /** El banco ya se conoce: los siguientes se leen solos. */
    public function knownBank(): void
    {
        [$now, $at] = [now(), now('America/Bogota')->subDays(40)->format('d/m/Y H:i')];
        $first = $this->travelTo(now()->subDays(40), fn () => $this->bank($this->notice(self::noticeText('PRIMER AVISO', '$1.000,00', 'M0000001', at: $at)))) ?? throw new RuntimeException('No quedó el primero.');
        $this->teach($first, ['amount' => '1.000,00', 'payer' => 'PRIMER AVISO', 'time' => $at, 'reference' => 'M0000001'])->assertOk();
        ($this->in)(fn () => BankPayment::query()->whereKey($first->id)->delete());
        $this->travelTo($now); // con una función, `travelTo` vuelve a la hora de verdad
    }

    public function person(string $first, ?string $last = null): Contact
    {
        $phone = '+57300'.str_pad((string) (++$this->people), 7, '0', STR_PAD_LEFT);

        return ($this->in)(fn () => Contact::query()->create(['phone' => $phone, 'phone_bidx' => BlindIndex::phone($this->ws->id, $phone), 'workspace_id' => $this->ws->id, 'first_name' => $first, 'last_name' => $last, 'country' => 'CO',
            'name_prefix_bidx' => IdentityResolver::namePrefixes($this->ws->id, trim($first.' '.$last))]));
    }

    /** @param array<string, mixed> $more */
    public function order(?Contact $contact, string $total, string $number, array $more = []): Order
    {
        $this->shop ??= $this->connectedSite($this->ws)[0];

        return ($this->in)(fn () => Order::query()->create($more + ['workspace_id' => $this->ws->id, 'site_id' => $this->shop->id, 'external_id' => $number, 'number' => $number, 'contact_id' => $contact?->id,
            'status' => 'on-hold', 'is_paid' => false, 'currency' => $this->ws->currency, 'subtotal' => $total, 'total' => $total, 'total_ws' => $total, 'refunded' => '0.00', 'created_at' => now()->subHours(3)]));
    }

    /** @param array<string, mixed> $more */
    public function payLink(?Contact $contact, string $amount, string $concept, array $more = []): PaymentLink
    {
        return ($this->in)(fn () => PaymentLink::query()->forceCreate($more + ['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'contact_id' => $contact?->id, 'kind' => 'payment', 'concept' => $concept,
            'amount' => $amount, 'currency' => $this->ws->currency, 'status' => 'pending', 'created_via' => 'inbox', 'created_by' => $this->owner->id, 'url' => 'https://pago.example/1', 'expires_at' => now()->addDays(2), 'created_at' => now()->subHours(5)]));
    }

    /** @param array<string, mixed> $more */
    public function chatOf(Contact $contact, array $more = []): Conversation
    {
        return ($this->in)(fn () => Conversation::query()->forceCreate($more + ['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'contact_id' => $contact->id,
            'status' => 'open', 'last_inbound_at' => now()->subHour(), 'last_message_at' => now()->subHour(), 'window_expires_at' => now()->addHours(23)]));
    }

    /** La persona mandó la foto de su comprobante por el chat y se leyó. */
    public function receipt(Conversation $chat, string $amount, ?string $reference = null): Message
    {
        return ($this->in)(function () use ($chat, $amount, $reference): Message {
            $message = Message::query()->forceCreate(['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'contact_id' => $chat->contact_id, 'channel_account_id' => $chat->channel_account_id, 'channel' => 'whatsapp',
                'direction' => 'in', 'source_type' => 'inbox', 'kind' => 'service', 'status' => 'delivered', 'created_at' => now(), 'payload' => ['type' => 'image', 'vision' => ['status' => 'done', 'kind' => 'payment_receipt',
                    'receipt' => ['amount' => $amount, 'currency' => null, 'reference' => $reference, 'date' => null, 'bank' => 'Banco de Ejemplo']]]]);
            ConversationEvent::record($this->ws->id, $chat->id, 'payment_receipt', 'ai', ['message' => $message->publicId(), 'amount' => $amount]);

            return $message;
        });
    }

    /**
     * De quién puede ser, como lo dice la app: «one: Pedido #1042 (same)».
     *
     * @return list<string>
     */
    public function owners(BankPayment $payment): array
    {
        $match = ($this->in)(fn () => PaymentMatcher::for($this->ws->id, $payment)->match($payment));

        return [$match->state, ...array_map(fn (Candidate $c): string => $c->of->label.' · '.$c->name.($c->receipt !== null ? ' · '.$c->receipt : '').($c->diff !== null ? ' · '.$c->diff : '').($c->of->paid ? ' · paid' : ''), $match->candidates)];
    }

    /** @return Collection<int, BankPayment> */
    public function bankPayments(): Collection
    {
        return BankPayment::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->orderBy('id')->get()->toBase();
    }

    public function mailOf(BankPayment $payment): InboundEmail
    {
        return InboundEmail::withoutWorkspaceScope()->findOrFail($payment->inbound_email_id);
    }
}
