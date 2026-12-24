<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Chat;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Runners\Own\OwnRunner;
use App\Domain\Intelligence\Ai\Agent\Runners\ShowsRequest;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Support\TeamApproval;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteFunnel;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\SalesQuotes\Support\QuotePath;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\SalesQuotes\Totals\QuoteTotals;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Mandar la cotización que armó el agente (0.92.0, docs/diseno/venta-en-el-chat.md §2.5), cuando la aprueba el equipo o la confirma el
 * cliente. Lo que se guarda al pedirlo se basta solo (`data`): se manda **eso**, aunque el borrador ya no esté o el catálogo haya cambiado.
 *
 * - Quien la aprueba puede cambiar las cantidades, los precios y hasta cuándo vale, y con cantidad cero quita algo. La IA, nunca.
 * - Si la persona ya tenía una de la IA esperando, se cambia **esa**: el mismo enlace, con lo nuevo.
 * - `key` es el `client_id` del borrador: pedir lo mismo dos veces, o tocar «Mandarla» dos veces, es la misma cotización.
 * - Si alguien del equipo abrió el borrador y lo cambió, ya no se manda desde aquí: se manda como la dejó.
 */
final class QuoteRunner extends OwnRunner implements ShowsRequest
{
    /** El mensaje con los botones tiene un largo máximo: las demás cosas se cuentan y un nombre largo se recorta. */
    private const SUMMARY_LINES = 10;

    private const SUMMARY_NAME = 60;

    public function __construct(private readonly QuoteDesk $desk) {}

    public function type(): string
    {
        return OwnThings::type(OwnThings::QUOTE);
    }

    /**
     * @param  SalesQuote|null  $was  la que ya tiene y cambia
     * @param  string|null  $note  lo especial que pidió, para el equipo
     * @param  list<string>  $review  por qué la tiene que ver una persona
     * @return array<string, mixed>
     */
    public static function data(QuoteOrder $order, string $key, ?SalesQuote $was, ?string $note, array $review): array
    {
        return ['key' => $key, 'quote' => $was?->publicId(), 'revision' => $was?->revision, 'currency' => $order->currency, 'data' => $order->input->toArray(), 'note' => $note, 'review' => $review];
    }

    /** Con lo que cambió quien la aprueba: `quantity:0`, `price:0` o `valid_until`. */
    public function values(AgentAction $action, array $input): array
    {
        $data = (array) ($input['data'] ?? []);
        $lines = array_values((array) ($data['lines'] ?? []));
        $out = [];
        foreach ($input as $key => $value) {
            if (preg_match('/^(quantity|price):(\d+)$/', (string) $key, $m) === 1 && isset($lines[(int) $m[2]])) {
                $value = is_scalar($value) ? trim((string) $value) : '';
                if ($m[1] === 'quantity' && is_numeric($value) && (float) $value === 0.0) {
                    $out[(int) $m[2]] = true;
                } else {
                    $line = (array) $lines[(int) $m[2]];
                    // El precio que le pone una persona a lo que escribió la IA ya es de la persona.
                    $lines[(int) $m[2]] = [$m[1] => $value !== '' ? $value : null] + ($m[1] === 'price' && ($line['source'] ?? null) === 'ai' ? ['source' => 'hand'] : []) + $line;
                }
                unset($input[$key]);
            }
        }
        if (array_key_exists('valid_until', $input)) {
            $data = ['valid_until' => $input['valid_until'], 'valid_days' => null] + $data;
            unset($input['valid_until']);
        }
        try {
            // Se revisa con todos, para que el problema diga en cuál está; después se quitan los que van en cero.
            $clean = QuoteInput::from(['lines' => $lines] + $data)->toArray();
        } catch (ValidationException $e) {
            $field = (string) array_key_first($e->errors());

            return [$input, ['field' => preg_match('/^lines\.(\d+)\.(\w+)$/', $field, $m) === 1 ? $m[2].':'.$m[1] : $field, 'message' => (string) ($e->errors()[$field][0] ?? $e->getMessage()), 'missing' => false]];
        }
        $clean['lines'] = array_values(array_diff_key((array) $clean['lines'], $out));
        $last = self::today()->addDays(QuoteInput::MAX_VALID_DAYS)->toDateString();
        $free = array_find_key(array_diff_key($lines, $out), fn (mixed $l): bool => (((array) $l)['price'] ?? null) === null);
        $problem = match (true) {
            $clean['lines'] === [] => ['field' => 'quantity:0', 'message' => (string) __('Deja al menos una cosa. Si no la quieres mandar, toca «No».'), 'missing' => false],
            $clean['valid_until'] !== null && ($clean['valid_until'] < self::today()->toDateString() || $clean['valid_until'] > $last) => ['field' => 'valid_until', 'missing' => false,
                'message' => (string) __('Elige hasta qué día vale: entre hoy y dentro de un año.')],
            $free !== null => ['field' => 'price:'.$free, 'message' => (string) __('Escribe el precio. Si no lo tienes, pon la cantidad en 0 y esto no va.'), 'missing' => true],
            default => null,
        };

        // Lo que había que mirar ya lo miró quien la está cambiando.
        return [['data' => $clean, 'review' => []] + $input, $problem];
    }

    public function system(AgentAction $action): string
    {
        return (string) __('tus cotizaciones');
    }

    /** «Ana pide 3 cosas: $2.400.000»: el aviso del equipo. */
    public function requestTitle(ActionCall $call): string
    {
        [$totals, $n, $was] = [self::totals($call->values), count(self::lines($call->values)), self::quote($call->values)];
        $what = $was !== null ? (string) __(':name quiere cambiar su cotización :number', ['name' => ':name', 'number' => (string) $was->number])
            : trans_choice('{1} :name pide una cosa|[2,*] :name pide :count cosas', $n, ['count' => $n, 'name' => ':name']);

        return $what.': '.($totals->missing > 0 ? (string) __('falta un precio') : self::money($totals->total, $call->values));
    }

    public function summary(ActionCall $call): string
    {
        $rows = array_map(fn (array $l): string => '• '.self::each(['name' => Str::limit((string) $l['name'], self::SUMMARY_NAME, '…')] + $l), self::lines($call->values));
        $more = count($rows) - self::SUMMARY_LINES;
        $rows = $more > 0 ? [...array_slice($rows, 0, self::SUMMARY_LINES), trans_choice('{1} • y una cosa más|[2,*] • y :count cosas más', $more, ['count' => $more])] : $rows;

        return implode("\n", [(string) __('Esto llevaría tu cotización:'), ...$rows, (string) __('Total: :total', ['total' => self::money(self::totals($call->values)->total, $call->values)]), (string) __('¿Te la mando?')]);
    }

    public function fields(ActionCall $call): array
    {
        [$values, $lines] = [$call->values, self::lines($call->values)];
        $totals = self::totals($values);
        $until = self::until($values);
        $was = self::quote($values);
        $out = [self::field('what', (string) __('Qué lleva'), implode(', ', array_map(self::each(...), $lines)))];
        $out[] = self::field('total', (string) __('Total'), $totals->missing > 0 ? (string) __('Falta un precio') : self::money($totals->total, $values));
        if (BigDecimal::of($totals->deposit)->isPositive()) {
            $out[] = self::field('deposit', (string) __('Anticipo'), self::money($totals->deposit, $values));
        }
        if ($was !== null) {
            $out[] = self::field('changes', (string) __('Cambia'), QuoteTexts::numbered($was));
        }
        if (($note = self::str($call, 'note')) !== '') {
            $out[] = self::field('note', (string) __('Pidió algo especial'), $note);
        }
        $out[] = self::field('valid_until', (string) __('Vale hasta'), QuoteTexts::day($until, $until->getTimezone()->getName()), 'date', $until->toDateString());
        // Se cambian en la tarjeta, en su renglón; lo que cambió se lee en «Qué lleva» y en «Total».
        foreach ($lines as $n => $line) {
            $out[] = self::field('quantity:'.$n, (string) __('Cantidad de :name', ['name' => $line['name']]), '', 'number', QuoteTexts::plain($line['quantity']));
            $out[] = ['value' => $line['price'] !== null ? QuoteTexts::plain($line['price']) : null, 'required' => $line['price'] === null]
                + self::field('price:'.$n, (string) __('Precio de :name', ['name' => $line['name']]), '', 'money') + ['currency' => (string) $values['currency']];
        }

        return $out;
    }

    public function cannot(ActionCall $call): ?string
    {
        if (self::str($call, 'quote') !== '') {
            $quote = self::quote($call->values);

            return match (true) {
                $quote === null => (string) __('Esa cotización ya no está.'),
                $quote->state() === 'accepted' => (string) __('Ya aceptó la que tenía. Si quiere algo más, hazle otra.'),
                ! $quote->waiting() => (string) __('La cotización que tenía ya no está abierta. Hazle otra.'),
                $quote->revision !== (int) $call->values['revision'] => (string) __('Alguien del equipo la cambió después de que la IA lo pidió. Ábrela para ver cómo quedó.'),
                default => null,
            };
        }
        $draft = self::draft($call->values);

        return match (true) {
            $draft === null => null,
            $draft->sent_at !== null => (string) __('Esta cotización ya se la mandaron.'),
            $draft->revision > 1 => (string) __('Alguien del equipo la abrió y la cambió. Mándala desde ahí, como quedó.'),
            default => null,
        };
    }

    public function run(ActionCall $call): ActionOutcome
    {
        $started = hrtime(true);
        $refused = fn (?string $why): ActionOutcome => ActionOutcome::failed('refused', intdiv(hrtime(true) - $started, 1_000_000), why: $why);
        if (($why = $this->cannot($call)) !== null || $call->contact === null || $call->conversation === null) {
            return $refused($why);
        }
        $by = $call->runId !== null ? AgentActionRun::query()->whereKey($call->runId)->first()?->decided_by : null;
        if ($by === null && ($why = self::needsTeam($call)) !== null) {
            return $refused($why); // la confirmó el cliente y mientras tanto cambió el tope
        }
        try {
            $quote = $this->send($call->values, $call, $by);
        } catch (QuoteRefused|ValidationException $e) {
            return $refused($e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : $e->getMessage());
        }
        rescue(fn () => QuoteFunnel::sent(self::workspace(), $quote)); // entra al embudo como la que manda una persona
        $until = $quote->expires_at !== null ? QuoteTexts::day($quote->expires_at, self::timezone()) : '';
        $total = QuoteTexts::money($quote->total, $quote->currency);

        return new ActionOutcome(true, null, intdiv(hrtime(true) - $started, 1_000_000), [(string) __('Cotización') => (string) $quote->number, (string) __('Total') => $total, (string) __('Vale hasta') => $until],
            left: ['say' => (string) __('Aquí está tu cotización: :total. Vale hasta el :day. Ábrela para ver todo y aceptarla:', ['total' => $total, 'day' => $until]), 'link' => QuoteLink::url(self::workspace(), $quote)]);
    }

    /** Cada renglón con lo que suma, el total y a dónde ir para cambiarle algo más. Con lo que hace falta para sumar mientras se cambia. */
    public function requestCard(ActionCall $call): array
    {
        $values = $call->values;
        [$data, $lines, $totals] = [(array) $values['data'], self::lines($values), self::totals($values)];
        $was = self::quote($values);
        $open = $was ?? self::draft($values);

        return [
            'kind' => 'quote', 'currency' => (string) $values['currency'],
            'lines' => array_map(fn (array $l, int $n): array => ['quantity' => QuoteTexts::plain($l['quantity']), 'price' => $l['price'] !== null ? QuoteTexts::plain($l['price']) : null, 'amount' => $totals->lines[$n]->net]
                + array_intersect_key($l, array_flip(['name', 'unit', 'discount_type', 'discount', 'tax_rate', 'optional', 'chosen', 'source'])), $lines, array_keys($lines)),
            'terms' => array_intersect_key($data, array_flip(['taxes', 'tax_rate', 'deposit_type', 'deposit'])),
            'subtotal' => $totals->subtotal, 'tax' => $totals->tax, 'total' => $totals->total, 'deposit' => $totals->deposit, 'missing' => $totals->missing,
            'valid_until' => self::until($values)->toDateString(), 'note' => $values['note'] ?? null, 'review' => array_values((array) ($values['review'] ?? [])),
            // La que cambia, con lo que valía.
            'was' => $was !== null ? ['number' => $was->number, 'total' => $was->total] : null,
            'path' => $open !== null ? QuotePath::panel($open) : null,
        ];
    }

    /** Una persona mandó el borrador que dejó la IA, por donde sea: ya nadie lo tiene que aprobar en el chat. */
    public static function handled(SalesQuote $quote): void
    {
        if ($quote->created_via === 'ai' && $quote->client_id !== null && $quote->contact_id !== null) {
            TeamApproval::handled($quote->contact_id, OwnThings::QUOTE, ['key' => $quote->client_id]);
        }
    }

    /** Por qué canal sale: el del chat. */
    public static function channel(Conversation $chat): string
    {
        return ChannelAccount::query()->find($chat->channel_account_id)?->channel->value ?? 'link';
    }

    /** @param array<string, mixed> $values */
    private function send(array $values, ActionCall $call, ?string $by): SalesQuote
    {
        $input = QuoteInput::from((array) $values['data']);
        $chat = $call->conversation;
        if ($chat === null || $input->totals((string) $values['currency'])->missing > 0) {
            throw QuoteRefused::because('missing_price');
        }

        return DB::transaction(function () use ($values, $input, $call, $chat, $by): SalesQuote {
            $was = self::quote($values);
            if ($was !== null) {
                return $this->desk->change($was, $input, (int) $values['revision'], $by);
            }
            $quote = $this->desk->create($input, $call->contact, $chat, via: 'ai', userId: $by, clientId: self::str($call, 'key'));
            // El borrador se dejó al pedirla: si quien la aprobó cambió algo, va como quedó.
            $quote = $quote->wasRecentlyCreated ? $quote : $this->desk->change($quote, $input, $quote->revision, $by);

            return $this->desk->sent($quote, self::channel($chat), $by);
        });
    }

    /** Sin nadie del equipo de por medio, el tope tiene que seguir alcanzando. */
    private static function needsTeam(ActionCall $call): ?string
    {
        $limit = OwnThings::quoteLimit(OwnThings::settingsOf(self::workspace()->id, $call->conversation), (string) $call->values['currency']);

        return $limit === null || BigDecimal::of(self::totals($call->values)->total)->isGreaterThan($limit) ? (string) __('Pasa de lo que tu agente puede cotizar solo: revísala y mándala tú.') : null;
    }

    /**
     * «2 × Vinilo blanco».
     *
     * @param  array<string, mixed>  $line
     */
    private static function each(array $line): string
    {
        return QuoteTexts::quantity((string) $line['quantity'], isset($line['unit']) ? (string) $line['unit'] : null).' × '.$line['name'];
    }

    /** @param array<string, mixed> $values */
    private static function totals(array $values): QuoteTotals
    {
        return QuoteInput::from((array) $values['data'])->totals((string) $values['currency']);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<array<string, mixed>>
     */
    private static function lines(array $values): array
    {
        return array_values((array) (((array) $values['data'])['lines'] ?? []));
    }

    /** @param array<string, mixed> $values */
    private static function money(string $amount, array $values): string
    {
        return QuoteTexts::money($amount, (string) $values['currency']);
    }

    /**
     * Hasta cuándo vale si se manda hoy.
     *
     * @param  array<string, mixed>  $values
     */
    private static function until(array $values): CarbonImmutable
    {
        $data = (array) $values['data'];

        return is_string($data['valid_until'] ?? null) ? CarbonImmutable::parse($data['valid_until'], self::timezone())
            : self::today()->addDays((int) ($data['valid_days'] ?? QuoteSettings::VALID_DAYS));
    }

    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    private static function timezone(): string
    {
        return QuoteDesk::timezoneOf(self::workspace());
    }

    /**
     * La que ya tiene la persona y se quiere cambiar.
     *
     * @param  array<string, mixed>  $values
     */
    private static function quote(array $values): ?SalesQuote
    {
        $id = $values['quote'] ?? null;

        return is_string($id) ? SalesQuote::findByPublicId($id)?->load('items') : null;
    }

    /**
     * El borrador que se dejó al pedirla.
     *
     * @param  array<string, mixed>  $values
     */
    private static function draft(array $values): ?SalesQuote
    {
        $key = $values['key'] ?? null;

        return is_string($key) && $key !== '' ? SalesQuote::query()->where('client_id', $key)->first() : null;
    }
}
