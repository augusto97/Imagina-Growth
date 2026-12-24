<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Models\FlowSuggestion;
use App\Support\Money\NumberStyle;

/**
 * Una mejora en palabras (0.89.0, `lang/es/flow_suggestions.php`): qué pasa hoy, qué cambia y cómo le fue. Toda cifra sale de `facts` o de
 * `result`; sin prometer resultados.
 */
final class SuggestionText
{
    public static function title(string $rule): string
    {
        return self::rule($rule, 'title');
    }

    /** Qué pasa hoy, con la cifra. */
    public static function why(FlowSuggestion $suggestion): string
    {
        $facts = (array) $suggestion->facts;
        $values = ['entered' => self::n($facts, 'entered'), 'people' => self::n($facts, 'people'), 'missed' => self::n($facts, 'missed'), 'sent' => self::n($facts, 'sent'), 'opened' => self::n($facts, 'opened'),
            'discount' => (string) ($facts['discount'] ?? '')];

        return match ($suggestion->rule) {
            'late' => self::rule('late', ($facts['event'] ?? null) === 'checkout.started' ? 'why_checkout' : 'why_cart', ['time' => self::time((int) ($facts['seconds'] ?? 0))]),
            'single_try' => self::rule('single_try', ($facts['known'] ?? false) ? 'why_'.($facts['kind'] ?? 'cart') : 'why_plain', $values),
            'idle_last' => self::rule('idle_last', str_starts_with((string) ($facts['event'] ?? ''), 'order.') ? 'why_order' : 'why_other', $values),
            default => self::rule($suggestion->rule, 'why', $values),
        };
    }

    /** Qué cambia. */
    public static function change(FlowSuggestion $suggestion): string
    {
        $facts = (array) $suggestion->facts;

        return match ($suggestion->rule) {
            'missing_channel' => self::rule('missing_channel', ($facts['first'] ?? true) ? 'change_first' : 'change_later'),
            'single_try' => self::rule('single_try', 'change_'.($facts['kind'] ?? 'cart').'_'.($facts['channel'] ?? 'email')),
            'unseen_replies' => self::rule('unseen_replies', ($facts['email'] ?? true) ? 'change_email' : 'change_team').(($facts['more'] ?? false) ? ' '.self::rule('unseen_replies', 'change_stops') : ''),
            default => self::rule($suggestion->rule, 'change'),
        };
    }

    /**
     * Cómo le fue: lo que pasó, lo que conviene y qué se comparó.
     *
     * @return array{text: string, advice: string|null, span: string|null}
     */
    public static function result(FlowSuggestion $suggestion): array
    {
        $r = (array) $suggestion->result;
        $kind = (string) ($r['kind'] ?? 'goal');
        $verdict = (string) ($r['verdict'] ?? '');
        /** @var array{people: int, reached: int} $before */
        $before = ($r['before'] ?? []) + ['people' => 0, 'reached' => 0];
        /** @var array{people: int, reached: int} $after */
        $after = ($r['after'] ?? []) + ['people' => 0, 'reached' => 0];
        $days = (int) ($r['days'] ?? MeasureSuggestion::DAYS);
        if ($verdict === MeasureSuggestion::FEW) {
            $values = ['after' => NumberStyle::format($after['people']), 'before' => NumberStyle::format($before['people'])];

            return ['text' => $kind === 'replies' ? trans_choice('flow_suggestions.result.few_replies', $after['people']) : self::text($kind === 'opens' ? 'few_opens' : 'few', $values), 'advice' => null, 'span' => null];
        }
        if ($kind === 'replies') {
            $text = trans_choice('flow_suggestions.result.replies', $after['reached'], ['people' => NumberStyle::format($after['people'])]);

            return ['text' => $before['people'] === 0 ? $text : $text.' '.trans_choice('flow_suggestions.result.replies_before', $before['reached'], ['people' => NumberStyle::format($before['people'])]), 'advice' => null, 'span' => self::text('span', ['days' => $days])];
        }
        [$was, $is] = self::perHundred($before, $after);
        $text = $kind === 'opens' ? self::text('opens', ['after' => $is, 'before' => $was]) : self::text('goal', ['verb' => self::text('verbs.'.self::verb($suggestion, $kind)), 'after' => $is, 'before' => $was]);
        if (isset($r['coupons'])) {
            $text .= ' '.self::text('coupons', ['after' => NumberStyle::format((int) $r['coupons']['after']), 'before' => NumberStyle::format((int) $r['coupons']['before'])]);
        }

        $advice = $was === $is ? 'equal' : $verdict;

        return ['text' => $text, 'advice' => self::text($advice.($kind === 'opens' && $advice !== MeasureSuggestion::SAME ? '_opens' : '')), 'span' => self::text($kind === 'opens' ? 'span_opens' : 'span', ['days' => $days])];
    }

    /** Lo que hace quien llega a la meta. */
    private static function verb(FlowSuggestion $suggestion, string $kind): string
    {
        $event = (string) ($suggestion->result['event'] ?? '');

        return match (true) {
            $kind === 'engaged' => 'engaged',
            $event === 'order.paid' && $suggestion->fact('kind') === 'payment' => 'pay',
            str_starts_with($event, 'order.') => 'buy',
            $event === 'lead.won' => 'client',
            $event === 'appointment.booked' => 'book',
            default => 'goal',
        };
    }

    /**
     * «12 de cada 100» contra «8»: con un decimal si son pocas o si sin él se verían iguales.
     *
     * @param  array{people: int, reached: int}  $before
     * @param  array{people: int, reached: int}  $after
     * @return array{0: string, 1: string}
     */
    private static function perHundred(array $before, array $after): array
    {
        $b = $before['people'] > 0 ? 100 * $before['reached'] / $before['people'] : 0.0;
        $a = $after['people'] > 0 ? 100 * $after['reached'] / $after['people'] : 0.0;
        $decimals = min($a, $b) < 10 || round($a) === round($b) ? 1 : 0;
        $write = fn (float $x): string => NumberStyle::format($x, fmod(round($x, $decimals), 1.0) === 0.0 ? 0 : $decimals);

        return [$write($b), $write($a)];
    }

    /** «4 horas», «2 días». */
    private static function time(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);

        return $hours < 48 ? trans_choice('{1} una hora|[2,*] :count horas', $hours) : trans_choice('{1} un día|[2,*] :count días', (int) round($hours / 24));
    }

    /** @param  array<string, mixed>  $facts */
    private static function n(array $facts, string $key): string
    {
        return NumberStyle::format((float) ($facts[$key] ?? 0));
    }

    /** @param  array<string, string>  $values */
    private static function rule(string $rule, string $key, array $values = []): string
    {
        return (string) __("flow_suggestions.rules.{$rule}.{$key}", $values);
    }

    /** @param  array<string, string|int>  $values */
    private static function text(string $key, array $values = []): string
    {
        return (string) __('flow_suggestions.result.'.$key, $values);
    }
}
