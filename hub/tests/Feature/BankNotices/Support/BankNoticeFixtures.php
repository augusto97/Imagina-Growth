<?php

declare(strict_types=1);

namespace Tests\Feature\BankNotices\Support;

use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Support\DnsResolver;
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
        $at = now('America/Bogota')->subDays(40)->format('d/m/Y H:i');
        $first = $this->travelTo(now()->subDays(40), fn () => $this->bank($this->notice(self::noticeText('PRIMER AVISO', '$1.000,00', 'M0000001', at: $at)))) ?? throw new RuntimeException('No quedó el primero.');
        $this->teach($first, ['amount' => '1.000,00', 'payer' => 'PRIMER AVISO', 'time' => $at, 'reference' => 'M0000001'])->assertOk();
        ($this->in)(fn () => BankPayment::query()->whereKey($first->id)->delete());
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
