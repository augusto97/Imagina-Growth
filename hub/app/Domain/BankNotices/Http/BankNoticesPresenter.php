<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Http;

use App\Domain\BankNotices\Models\BankNoticePattern;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Support\AutoConfirm;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que muestra «Avisos del banco» (0.96.0).
 */
final class BankNoticesPresenter
{
    private const WAITING = 30;

    /** @return array<string, mixed> */
    public static function settings(Workspace $workspace, bool $manages, bool $seesAll): array
    {
        $senders = BankNoticeSender::query()->where('workspace_id', $workspace->id)->with('patterns')->orderBy('name')->orderBy('id')->get()
            ->filter(fn (BankNoticeSender $s): bool => $s->patterns->contains('kind', BankNoticePattern::INCOME))->values();
        $waiting = $seesAll ? BankPayment::query()->where('workspace_id', $workspace->id)->whereIn('state', [BankPayment::UNREAD, BankPayment::UNPROVEN])->orderByDesc('sent_at')->limit(self::WAITING)->get() : collect();
        $mails = InboundEmail::query()->where('workspace_id', $workspace->id)->whereIn('id', $waiting->pluck('inbound_email_id')->filter()->all())->get()->keyBy('id');

        return [
            'can' => ['manage' => $manages, 'see_all' => $seesAll],
            'currency' => $workspace->currency,
            // Por dónde llegan. Sin ninguna, falta conectarlo; `ready`: la plataforma ya puede recibir correos.
            'ready' => Mailboxes::ready(),
            'boxes' => self::boxes($workspace, $manages),
            'senders' => $senders->map(fn (BankNoticeSender $s): array => self::sender($s, $workspace))->all(),
            'waiting' => $waiting->map(fn (BankPayment $p): array => self::waiting($p, $mails->get((string) $p->inbound_email_id), $senders->all()))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function sender(BankNoticeSender $sender, Workspace $workspace): array
    {
        $last = $sender->patterns->max('last_read_at');
        $offer = AutoConfirm::offer($sender);

        return ['id' => $sender->publicId(), 'name' => $sender->name, 'domain' => $sender->domain, 'last_read_at' => $last?->toIso8601String(),
            'read' => (int) $sender->patterns->where('kind', BankNoticePattern::INCOME)->sum('times_read'),
            // «Que se confirme solo»: si ya se puede, cuántos faltan, hasta cuánto y por qué se apagó.
            'auto' => ['on' => $sender->auto_confirm, 'offer' => $offer, 'streak' => $offer === 'counting' ? AutoConfirm::streak($sender) : null, 'needed' => AutoConfirm::NEEDED,
                'cap' => $sender->auto_cap ?? AutoConfirm::cap($workspace->currency), 'off_reason' => $sender->auto_off_reason, 'off_at' => $sender->auto_off_at?->toIso8601String()]];
    }

    /** @return list<array{id: string, email: string|null, address: string|null, last_received_at: string|null}> */
    private static function boxes(Workspace $workspace, bool $manages): array
    {
        $live = ChannelAccount::query()->where('workspace_id', $workspace->id)->where('provider', ChannelAccount::MAILBOX)->where('status', '!=', 'disconnected')->select('id');

        return array_values(InboundMailbox::query()->where('workspace_id', $workspace->id)->where('bank_notices', true)->whereIn('channel_account_id', $live)->orderBy('id')->get()
            ->map(fn (InboundMailbox $b): array => ['id' => $b->publicId(), 'email' => $b->public_address, 'address' => $manages ? Mailboxes::address($b) : null, 'last_received_at' => $b->last_received_at?->toIso8601String()])->all());
    }

    /**
     * @param  list<BankNoticeSender>|array<int, BankNoticeSender>  $senders
     * @return array<string, mixed>
     */
    private static function waiting(BankPayment $payment, ?InboundEmail $email, array $senders): array
    {
        $known = array_values(array_filter($senders, fn (BankNoticeSender $s): bool => $s->domain === $payment->domain))[0] ?? null;
        $to = (array) ($email->envelope['to'] ?? []);

        return ['id' => $payment->publicId(), 'state' => $payment->state, 'reason' => $payment->reason, 'domain' => $payment->domain, 'bank' => $known?->name,
            'from' => $email->envelope['from'] ?? null, 'from_name' => $email->envelope['from_name'] ?? null, 'to' => $payment->reason === BankPayment::RECIPIENT ? ($to[0] ?? null) : null,
            'subject' => $email?->subject, 'sent_at' => $payment->sent_at->toIso8601String(), 'text' => $email?->content() !== null,
            // Un dominio casi igual al de un banco que ya se conoce es la trampa de siempre.
            'like' => $known === null ? self::like($payment->domain, $senders) : null];
    }

    /** @param array<int, BankNoticeSender> $senders */
    private static function like(string $domain, array $senders): ?string
    {
        foreach ($senders as $sender) {
            if (levenshtein($domain, $sender->domain) <= 2 || str_contains(str_replace(['-', '.'], '', $domain), str_replace(['-', '.'], '', explode('.', $sender->domain)[max(0, substr_count($sender->domain, '.') - 1)]))) {
                return $sender->domain;
            }
        }

        return null;
    }
}
