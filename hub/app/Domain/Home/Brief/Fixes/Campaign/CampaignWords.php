<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes\Campaign;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Intelligence\Insights\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * La revisión de una campaña (`ReviewCampaign`), dicha en la hoja de un punto (0.89.0): a cuántas personas les llega de verdad (las que se
 * pueden escribir, no las del grupo) y quiénes quedan fuera, cuánto cuesta y cuándo sale.
 */
final class CampaignWords
{
    /** Quienes sí la reciben, pero después: ya les llegó otro mensaje hace poco. */
    private const RECENT = [PolicyDecision::FREQUENCY_DAY, PolicyDecision::FREQUENCY_WEEK, PolicyDecision::FREQUENCY_CHANNEL_WEEK, PolicyDecision::FREQUENCY_PREFERENCE, PolicyDecision::META_MARKETING_LIMIT];

    /**
     * @param  array<string, mixed>  $review  `ReviewCampaign`: `{cost, compliance}`
     * @return list<array{key: string, label: string, value: string, hint: string|null}>
     */
    public static function figures(array $review, CampaignTime $time, string $channel, CarbonImmutable $now): array
    {
        $who = $review['compliance'];
        $receives = (int) $who['will_receive'];
        $count = Money::number($receives);

        return [
            self::figure('people', $who['estimated'] ? __('brief.campaign.people.about', ['count' => $count]) : trans_choice('brief.campaign.people.value', $receives, ['count' => $count]),
                $who['audience'] > $receives ? (string) __('brief.campaign.people.of', ['total' => Money::number((int) $who['audience']), 'reasons' => self::out($who, $channel)]) : null),
            self::cost($review['cost']),
            self::figure('when', $time->soon ? __('brief.campaign.when.soon') : Str::ucfirst($time->words($now)), $time->why !== null ? (string) __('brief.campaign.when.'.$time->why) : null),
        ];
    }

    /** @return array{key: string, label: string, value: string, hint: string|null} */
    private static function figure(string $key, string $value, ?string $hint): array
    {
        return ['key' => $key, 'label' => (string) __('brief.campaign.'.$key.'.label'), 'value' => $value, 'hint' => $hint];
    }

    /**
     * Quiénes quedan fuera, los dos motivos que más pesan y los demás juntos: «2 no aceptaron recibir promociones por correo y 1 se dio de baja».
     *
     * @param  array<string, mixed>  $who
     */
    public static function out(array $who, string $channel): string
    {
        $words = ['channel' => __('brief.campaign.channel.by_'.$channel), 'address' => __('brief.campaign.channel.address_'.$channel)];
        $say = fn (string $reason, int $count): string => trans_choice('brief.campaign.out.'.(Lang::has('brief.campaign.out.'.$reason) ? $reason : 'other'), $count, ['count' => Money::number($count)] + $words);
        $reasons = array_values((array) $who['excluded']);
        $parts = array_map(fn (array $r) => $say((string) $r['reason'], (int) $r['count']), array_slice($reasons, 0, 2));
        $rest = (int) array_sum(array_column(array_slice($reasons, 2), 'count')) + (int) ($who['holdout'] ?? 0);
        if ($rest > 0) {
            $parts[] = $say('other', $rest);
        }
        $last = array_pop($parts);

        return $parts === [] ? (string) $last : implode(', ', $parts).' '.__('brief.and').' '.$last;
    }

    /**
     * Lo que conviene saber antes de aprobar.
     *
     * @param  array<string, mixed>  $who
     * @return list<string>
     */
    public static function notes(array $who, ?int $expected): array
    {
        $notes = [];
        if ($expected !== null && $expected !== (int) $who['audience']) {
            $notes[] = __('brief.campaign.notes.changed', ['before' => Money::number($expected), 'now' => Money::number((int) $who['audience'])]);
        }
        $later = (int) $who['deferred_total'];
        if ($later > 0) {
            $recent = array_diff(array_column((array) $who['deferred'], 'reason'), self::RECENT) === [];
            $notes[] = trans_choice('brief.campaign.notes.'.($recent ? 'later_recent' : 'later'), $later, ['count' => Money::number($later)]);
        }
        if (is_array($who['meta_limit'] ?? null)) {
            $notes[] = __('brief.campaign.notes.meta_limit', ['count' => Money::number((int) $who['meta_limit']['limit']), 'days' => $who['meta_limit']['days']]);
        }
        if (is_array($who['warmup'] ?? null)) {
            $notes[] = __('brief.campaign.notes.warmup', ['days' => $who['warmup']['days']]);
        }

        return $notes;
    }

    /**
     * @param  array<string, mixed>  $cost
     * @return array{key: string, label: string, value: string, hint: string|null}
     */
    private static function cost(array $cost): array
    {
        // Sin la tasa del día, en dólares, como la revisión de una campaña.
        [$amount, $currency] = is_numeric($cost['total_local']) ? [(float) $cost['total_local'], (string) $cost['currency']] : [(float) $cost['total_usd'], 'USD'];
        $say = fn (float|int $value): string => ($currency === 'USD' ? 'US' : '').Money::format($value, $currency);

        return self::figure('cost', match (true) {
            (bool) $cost['unpriced'] => __('brief.campaign.cost.your_plan'),
            $amount > 0 && $say($amount) === $say(0) => __('brief.campaign.cost.under', ['amount' => $say(0.01) !== $say(0) ? $say(0.01) : $say(1)]),
            default => $say($amount),
        }, $cost['missing_rates'] ? __('brief.campaign.cost.missing') : (string) $cost['note']);
    }
}
