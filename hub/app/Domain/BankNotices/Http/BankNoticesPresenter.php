<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Http;

use App\Domain\BankNotices\Models\BankNoticePattern;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Messaging\Models\InboundEmail;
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
            'senders' => $senders->map(fn (BankNoticeSender $s): array => self::sender($s))->all(),
            'waiting' => $waiting->map(fn (BankPayment $p): array => self::waiting($p, $mails->get((string) $p->inbound_email_id), $senders->all()))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function sender(BankNoticeSender $sender): array
    {
        $last = $sender->patterns->max('last_read_at');

        return ['id' => $sender->publicId(), 'name' => $sender->name, 'domain' => $sender->domain, 'last_read_at' => $last?->toIso8601String(),
            'read' => (int) $sender->patterns->where('kind', BankNoticePattern::INCOME)->sum('times_read')];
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
