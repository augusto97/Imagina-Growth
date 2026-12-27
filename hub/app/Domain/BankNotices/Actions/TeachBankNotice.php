<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Actions;

use App\Domain\BankNotices\Jobs\LookAtBankPayment;
use App\Domain\BankNotices\Models\BankNoticePattern;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Reading\BankNotices;
use App\Domain\BankNotices\Reading\MoneyWords;
use App\Domain\BankNotices\Reading\NoticeAmount;
use App\Domain\BankNotices\Reading\NoticeReader;
use App\Domain\BankNotices\Reading\NoticeText;
use App\Domain\BankNotices\Reading\NoticeTime;
use App\Domain\BankNotices\Reading\NoticeToken;
use App\Domain\BankNotices\TakeBankNotice;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alguien señala en un aviso cuál es el valor y quién pagó, y desde ahí se reconocen los siguientes de ese banco (0.96.0,
 * docs/diseno/correo-que-entra.md §5). Solo se aprende de uno con la firma comprobada, y antes de guardar se vuelve a leer el mismo: si no da lo
 * que la persona dijo, no se aprende.
 *
 * @phpstan-import-type Fields from NoticeReader
 * @phpstan-import-type Way from NoticeReader
 */
final class TeachBankNotice
{
    /** Cuántos tipos de aviso se guardan por banco. */
    private const PATTERNS_MAX = 30;

    /** Cuántos de los que esperaban se vuelven a leer. */
    private const AGAIN_MAX = 60;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * El aviso, palabra por palabra, para señalar cada dato.
     *
     * @return array{subject: string|null, lines: list<list<array{i: int, text: string, spaced: bool, amount: bool}>>}|null null si el correo ya se borró
     */
    public static function words(BankPayment $payment): ?array
    {
        $mail = self::mail($payment);
        if ($mail === null) {
            return null;
        }
        $notice = NoticeText::of($mail[0], $mail[1], false);
        $amounts = array_flip($notice->amounts());
        $lines = [];
        foreach ($notice->tokens as $i => $token) {
            $lines[$token->line][] = ['i' => $i, 'text' => $token->text, 'spaced' => $token->spaced, 'amount' => isset($amounts[$i])];
        }
        $subject = $mail[0] !== '' ? $mail[0] : null;

        return ['subject' => $subject, 'lines' => array_values($lines)];
    }

    /**
     * Lo que se entendió de lo que señaló, sin guardar nada.
     *
     * @param  Fields  $fields
     * @param  string|null  $value  cuál de las dos lecturas del valor es, si se podía leer de dos formas
     * @return array{amount: string|null, currency: string, options: list<string>, payer: string|null, time: string|null, reference: string|null, doubts: bool}
     */
    public function check(Workspace $workspace, BankPayment $payment, array $fields, ?string $value = null): array
    {
        [$subject, $text] = $this->teachable($payment);
        $notice = NoticeText::of($subject, $text, false);
        $fields = self::fields($notice, $fields);
        $at = $fields['amount'][0];
        $readings = NoticeAmount::readings($notice->tokens[$at]->text);
        $currency = NoticeAmount::currency($notice->currencies($at), $workspace->currency);
        if ($readings === [] || $currency === null) {
            throw self::refuse('fields.amount', __('Eso no parece un valor. Toca el número de cuánto te pagaron.'));
        }
        $chosen = count($readings) === 1 ? $readings[0] : (array_values(array_filter($readings, fn (NoticeAmount $r): bool => $r->value === $value))[0] ?? null);
        $said = fn (string $field): ?string => isset($fields[$field]) ? trim($notice->raw(...$fields[$field]), " \t.,;:-") : null;

        return [
            'amount' => $chosen?->value, 'currency' => $currency, 'options' => $chosen === null ? array_map(fn (NoticeAmount $r): string => $r->value, $readings) : [],
            'payer' => $said('payer'),
            'time' => isset($fields['time']) ? NoticeTime::read($said('time'), $workspace->timezone, CarbonImmutable::instance($payment->sent_at))->toIso8601String() : null,
            'reference' => $said('reference'),
            // «Realizaste una compra por…»: se pregunta si de verdad es plata que entró.
            'doubts' => array_filter($notice->moneyLines($fields), MoneyWords::comesIn(...)) === [] && array_filter($notice->moneyLines($fields), MoneyWords::doubts(...)) !== [],
        ];
    }

    /**
     * @param  Fields  $fields
     * @param  string|null  $name  cómo se llama ese banco, para el negocio
     * @return int cuántos de los que esperaban ya se pudieron leer, con este
     */
    public function handle(Workspace $workspace, BankPayment $payment, array $fields, ?string $value, ?string $name, string $userId): int
    {
        $said = $this->check($workspace, $payment, $fields, $value);
        if ($said['amount'] === null) {
            throw self::refuse('value', __('Ese valor se puede leer de dos formas. Dinos cuál es.'));
        }
        [$subject, $text] = $this->teachable($payment);
        $notice = NoticeText::of($subject, $text, false);
        $fields = self::fields($notice, $fields);
        $style = array_values(array_filter(NoticeAmount::readings($notice->tokens[$fields['amount'][0]]->text), fn (NoticeAmount $r): bool => $r->value === $said['amount']))[0]->style();
        $ways = NoticeReader::learn($subject, $text, $fields);
        $again = NoticeReader::read($ways, $style, $workspace->currency, $subject, $text);
        if ($again === null || $again->amount !== $said['amount'] || $again->payer !== $said['payer']) {
            throw self::refuse('fields.amount', isset($fields['payer'])
                ? __('No encontramos una forma segura de reconocer los siguientes: en este aviso hay otro dato igual a uno de los que señalaste. Prueba a señalar solo el valor, o el que está en otra parte del correo.')
                : __('No encontramos una forma segura de reconocer los siguientes: hay otro número en el mismo sitio. Prueba a señalar el valor en otra parte del correo.'));
        }

        return DB::transaction(function () use ($workspace, $payment, $ways, $style, $name, $userId): int {
            $sender = $this->sender($workspace, $payment, $name);
            $this->learn($sender, $ways, $style, $userId);
            $this->audit->handle('bank_notice.taught', $sender, ['name' => $sender->name, 'domain' => $sender->domain], $workspace->id);

            return $this->again($workspace, $sender, $payment);
        });
    }

    /** «No es plata que entra»: ese y los que sean iguales no se vuelven a mostrar, y no queda nada guardado de ellos. */
    public function ignore(Workspace $workspace, BankPayment $payment, string $userId): int
    {
        [$subject, $text] = $this->teachable($payment);

        return DB::transaction(function () use ($workspace, $payment, $subject, $text, $userId): int {
            $sender = $this->sender($workspace, $payment, null, trust: false);
            BankNoticePattern::query()->create(['workspace_id' => $workspace->id, 'sender_id' => $sender->id, 'kind' => BankNoticePattern::IGNORE, 'ways' => NoticeReader::learnToIgnore($subject, $text), 'taught_by' => $userId]);
            $this->trim($sender);
            $this->audit->handle('bank_notice.ignored', $sender, ['name' => $sender->name, 'domain' => $sender->domain], $workspace->id);
            self::drop($payment);

            return $this->again($workspace, $sender);
        });
    }

    /** Borra un aviso y lo que decía su correo. */
    public static function drop(BankPayment $payment): void
    {
        InboundEmail::query()->where('workspace_id', $payment->workspace_id)->whereKey((string) $payment->inbound_email_id)
            ->update(['reason' => TakeBankNotice::IGNORED, 'subject' => null, 'envelope' => null, 'writer' => null, 'writer_bidx' => null, 'content' => null]);
        $payment->delete();
    }

    /** @return array{0: string, 1: string} el asunto y lo que dice */
    private function teachable(BankPayment $payment): array
    {
        abort_unless(in_array($payment->state, [BankPayment::UNREAD, BankPayment::OPEN], true), 409, __('Este aviso ya se resolvió.'));

        return self::mail($payment) ?? abort(410, __('El correo de este aviso ya se borró. Enséñanos con el próximo que llegue.'));
    }

    /** @return array{0: string, 1: string}|null */
    private static function mail(BankPayment $payment): ?array
    {
        $email = $payment->inbound_email_id !== null && $payment->state !== BankPayment::UNPROVEN ? InboundEmail::query()->where('workspace_id', $payment->workspace_id)->find($payment->inbound_email_id) : null;
        $text = $email?->content()['text'] ?? null;

        return $email !== null && $text !== null && $email->signed_by === $payment->domain ? [BankNotices::subject($payment, $email), $text] : null;
    }

    private function sender(Workspace $workspace, BankPayment $payment, ?string $name, bool $trust = true): BankNoticeSender
    {
        $email = InboundEmail::query()->where('workspace_id', $workspace->id)->find((string) $payment->inbound_email_id);
        $sender = BankNoticeSender::query()->firstOrNew(['workspace_id' => $workspace->id, 'domain' => $payment->domain]);
        $said = trim((string) $name) !== '' ? $name : ($sender->exists ? $sender->name : ($email->envelope['from_name'] ?? null));
        $sender->setAttribute('name', mb_substr(trim((string) $said) !== '' ? trim((string) $said) : $payment->domain, 0, 80));
        if ($trust) {
            $to = $payment->covers('to') ? array_map(BlindIndex::normalizeEmail(...), (array) ($email->envelope['to'] ?? [])) : [];
            $sender->forceFill(['recipients' => array_values(array_unique([...($sender->recipients ?? []), ...$to])) ?: null, 'asked_at' => null]);
        }
        $sender->save();

        return $sender;
    }

    /**
     * @param  list<Way>  $ways
     * @param  array{thousands: string|null, decimal: string|null}  $style
     */
    private function learn(BankNoticeSender $sender, array $ways, array $style, string $userId): void
    {
        foreach (BankNoticePattern::query()->where('workspace_id', $sender->workspace_id)->where('sender_id', $sender->id)->where('kind', BankNoticePattern::INCOME)->get() as $pattern) {
            $both = NoticeReader::merge($pattern->ways, $ways);
            if ($both !== null) {
                $known = array_filter($pattern->style ?? [], fn (?string $sign): bool => $sign !== null && ! in_array($sign, $style, true));
                $pattern->forceFill(['ways' => $both, 'style' => ['thousands' => $style['thousands'] ?? $known['thousands'] ?? null, 'decimal' => $style['decimal'] ?? $known['decimal'] ?? null], 'taught_by' => $userId])->save();

                return;
            }
        }
        BankNoticePattern::query()->create(['workspace_id' => $sender->workspace_id, 'sender_id' => $sender->id, 'kind' => BankNoticePattern::INCOME, 'ways' => $ways, 'style' => $style, 'taught_by' => $userId]);
        $this->trim($sender);
    }

    private function trim(BankNoticeSender $sender): void
    {
        $extra = BankNoticePattern::query()->where('workspace_id', $sender->workspace_id)->where('sender_id', $sender->id)->orderByDesc('updated_at')->orderByDesc('id')->skip(self::PATTERNS_MAX)->take(100)->pluck('id');
        BankNoticePattern::query()->where('workspace_id', $sender->workspace_id)->whereIn('id', $extra->all())->delete();
    }

    /** Vuelve a leer los de ese banco que estaban esperando. */
    private function again(Workspace $workspace, BankNoticeSender $sender, ?BankPayment $taught = null): int
    {
        $waiting = BankPayment::query()->where('workspace_id', $workspace->id)->where('domain', $sender->domain)
            ->where(fn ($q) => $q->where('state', BankPayment::UNREAD)->when($taught?->state === BankPayment::OPEN, fn ($q) => $q->orWhere('id', $taught?->id)))->orderBy('id')->limit(self::AGAIN_MAX)->get();
        $read = 0;
        foreach ($waiting as $payment) {
            $email = InboundEmail::query()->where('workspace_id', $workspace->id)->find((string) $payment->inbound_email_id);
            $text = $email?->content()['text'] ?? null;
            if ($email === null || $text === null) {
                continue;
            }
            $to = array_map(BlindIndex::normalizeEmail(...), (array) ($email->envelope['to'] ?? []));
            $payment->forceFill(['sender_id' => $sender->id, 'to_proven' => $payment->covers('to') && array_intersect($to, $sender->recipients ?? []) !== []]);
            $state = BankNotices::read($workspace, $payment, $sender, BankNotices::subject($payment, $email), $text);
            if ($state === BankNoticePattern::IGNORE || $state === null || ($state === BankPayment::OPEN && BankNotices::repeats($payment))) {
                self::drop($payment);

                continue;
            }
            $payment->save();
            if ($state === BankPayment::OPEN) {
                $read++;
                DB::afterCommit(fn () => LookAtBankPayment::dispatch($workspace->id, $payment->id, true));
            }
        }

        return $read;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return Fields
     */
    private static function fields(NoticeText $notice, array $fields): array
    {
        $out = [];
        foreach (NoticeReader::FIELDS as $name) {
            if (! isset($fields[$name])) {
                continue;
            }
            [$from, $to] = [(int) ($fields[$name][0] ?? -1), (int) ($fields[$name][1] ?? -1)];
            if (! isset($notice->tokens[$from], $notice->tokens[$to]) || $to < $from || $to - $from > 20 || $notice->line($from) !== $notice->line($to)) {
                throw self::refuse('fields.'.$name, __('Señala palabras seguidas de una misma línea.'));
            }
            foreach ($out as [$a, $b]) {
                if ($from <= $b && $to >= $a) {
                    throw self::refuse('fields.'.$name, __('Dos datos no pueden estar en el mismo sitio.'));
                }
            }
            // Los signos de los lados no son del nombre.
            while ($from < $to && $notice->tokens[$from]->type === NoticeToken::MARK) {
                $from++;
            }
            while ($to > $from && $notice->tokens[$to]->type === NoticeToken::MARK) {
                $to--;
            }
            $out[$name] = [$from, $to];
        }
        $amount = $out['amount'] ?? throw self::refuse('fields.amount', __('Toca el valor que te pagaron.'));
        for ($i = $amount[0]; $i <= $amount[1]; $i++) {
            if ($notice->tokens[$i]->type === NoticeToken::NUMBER) {
                return ['amount' => [$i, $i]] + $out;
            }
        }
        throw self::refuse('fields.amount', __('Eso no parece un valor. Toca el número de cuánto te pagaron.'));
    }

    private static function refuse(string $field, string $why): ValidationException
    {
        return ValidationException::withMessages([$field => $why]);
    }
}
