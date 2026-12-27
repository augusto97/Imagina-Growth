<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Reading;

use Illuminate\Support\Str;

/**
 * El aviso de un banco, palabra por palabra (0.96.0, docs/diseno/correo-que-entra.md §5). Con esto se dice **qué rodea** a cada dato: así se
 * encuentra en el siguiente aunque cambien el nombre, el valor, la fecha y el largo de cada uno.
 *
 * Lo que cambia siempre (números, fechas, referencias) se guarda como `#`; los datos que alguien señaló, como `@valor`; el principio y el fin
 * de una línea, como `^` y `$`; un cambio de línea, como `¶`. Los signos y las monedas no cuentan.
 */
final readonly class NoticeText
{
    /** Cuánto se lee: un aviso cabe de sobra, y más abajo solo hay letra menuda. */
    private const READ = 12000;

    private const MAX_TOKENS = 1500;

    /** Una línea de un correo de texto se parte sola cerca de las 76 letras: esa sigue en la de abajo. */
    private const WRAPPED = 60;

    /** Hasta cuántas líneas después del último dato se mira qué pasó con la plata. */
    private const NEAR = 8;

    public const BEFORE = 5;

    public const AFTER = 3;

    private const SPLIT = '/(?<![\p{L}\d])[ap]\s?\.?\s?m(?![\p{L}\d])\.?|(?<![\p{L}\d])(?:COP|COL|MXN|MX|USD|US|VES|VED|BSS?)(?=\.?\s?\$?\d)|\d++(?:[.,\'’]\d++)*+|\p{L}[\p{L}\p{M}\d]*+|\S/iu';

    private const MONTHS = 'enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|setiembre|octubre|noviembre|diciembre|ene|feb|mar|abr|may|jun|jul|ago|sept?|set|oct|nov|dic';

    private const DAYS = 'lunes|martes|miercoles|jueves|viernes|sabado|domingo';

    /**
     * @param  list<NoticeToken>  $tokens
     * @param  array<int, true>  $hidden  las palabras que son del nombre de quien paga, donde estén
     */
    private function __construct(public array $tokens, private array $hidden = []) {}

    /**
     * El mismo aviso con el nombre de quien paga tapado en todas partes: muchos lo repiten en el asunto («Ana te envió $120.000»).
     *
     * @param  array{0: int, 1: int}  $payer
     */
    public function hiding(array $payer): self
    {
        $name = array_map(fn (NoticeToken $t): string => $t->fold, array_slice($this->tokens, $payer[0], $payer[1] - $payer[0] + 1));
        $words = array_values(array_filter($name, fn (string $w): bool => preg_match('/^\p{L}{3,}$/u', $w) === 1 && ! in_array($w, ['del', 'las', 'los'], true)));
        $hidden = [];
        foreach ($this->tokens as $i => $token) {
            if (in_array($token->fold, $words, true)) {
                $hidden[$i] = true;
            }
            foreach ($name as $n => $word) {
                if (! isset($this->tokens[$i + $n]) || $this->tokens[$i + $n]->fold !== $word) {
                    continue 2;
                }
            }
            $hidden += array_fill($i, count($name), true); // entero, con sus iniciales
        }

        return new self($this->tokens, $hidden);
    }

    /**
     * @param  bool  $join  une las líneas que se partieron solas. Un aviso se lee de las dos formas: dónde se parte depende del largo del nombre
     */
    public static function of(string $subject, string $text, bool $join = true): self
    {
        $lines = [trim((string) preg_replace('/\s+/u', ' ', mb_substr($subject, 0, 300)))];
        $previous = '';
        $row = 0;
        $tokens = self::split($lines[0], 0);
        foreach (preg_split('/\R/u', mb_substr($text, 0, self::READ)) ?: [] as $line) {
            $clean = trim($line);
            if ($clean === '') {
                $previous = '';

                continue;
            }
            $continues = $join && mb_strlen($previous) >= self::WRAPPED && (preg_match('/[.:;!?]$/u', $previous) !== 1 || preg_match('/^\p{Ll}/u', $clean) === 1);
            $row = $continues ? $row : $row + 1;
            $previous = $clean;
            array_push($tokens, ...self::split($clean, $row));
            if (count($tokens) >= self::MAX_TOKENS) {
                break;
            }
        }

        return new self(array_values(array_slice($tokens, 0, self::MAX_TOKENS)));
    }

    /** Lo que dice de una palabra a otra, como está escrito. */
    public function raw(int $from, int $to): string
    {
        $out = '';
        for ($i = $from; $i <= $to && isset($this->tokens[$i]); $i++) {
            $out .= ($i > $from && $this->tokens[$i]->spaced ? ' ' : '').$this->tokens[$i]->text;
        }

        return $out;
    }

    /**
     * Las monedas pegadas a un número: «US$ 500», «1.250,50 Bs».
     *
     * @return list<string>
     */
    public function currencies(int $at): array
    {
        $out = [];
        for ($i = $at - 1; $i >= max(0, $at - 4) && $this->beside($i, $at); $i--) {
            if ($this->tokens[$i]->type === NoticeToken::CURRENCY) {
                $out[] = $this->tokens[$i]->fold;
            } elseif ($this->tokens[$i]->text !== '.') {
                break;
            }
        }
        for ($i = $at + 1; $i <= $at + 2 && $this->beside($i, $at) && $this->tokens[$i]->type === NoticeToken::CURRENCY; $i++) {
            $out[] = $this->tokens[$i]->fold;
        }

        return $out;
    }

    private function beside(int $i, int $at): bool
    {
        return isset($this->tokens[$i]) && $this->tokens[$i]->line === $this->tokens[$at]->line;
    }

    /**
     * Lo que hay antes, de lo más cercano a lo más lejano. En una línea que empieza con el dato («Valor» arriba y «$120.000» abajo), lo de la
     * línea anterior. Para en un dato de largo variable: lo de más atrás se movería con él.
     *
     * @param  array<string, array{0: int, 1: int}>  $fields  los datos que ya se sabe dónde están
     * @return list<string>
     */
    public function before(int $at, array $fields = []): array
    {
        $out = [];
        $line = $this->tokens[$at]->line;
        $words = false;
        while (count($out) < self::BEFORE) {
            foreach (array_reverse($this->items($line, $fields)) as [$item, $from, $to]) {
                if ($to >= $at) {
                    continue;
                }
                if ($item[0] === '@' && $item !== '@amount') {
                    return $out;
                }
                $out[] = $item;
                $words = $words || self::says($item);
                if (count($out) >= self::BEFORE) {
                    return $out;
                }
            }
            $out[] = '^';
            $line--;
            if ($words || $line < 0 || count($out) >= self::BEFORE) {
                return $out;
            }
            $out[] = '¶';
        }

        return $out;
    }

    /**
     * Lo que sigue en la misma línea.
     *
     * @param  array<string, array{0: int, 1: int}>  $fields
     * @return list<string>
     */
    public function after(int $at, array $fields = []): array
    {
        $out = [];
        foreach ($this->items($this->tokens[$at]->line, $fields) as [$item, $from, $to]) {
            if ($from <= $at) {
                continue;
            }
            if ($item[0] === '@' && $item !== '@amount') {
                return $out;
            }
            $out[] = $item;
            if (count($out) >= self::AFTER) {
                return $out;
            }
        }
        $out[] = '$';

        return $out;
    }

    /**
     * Las líneas que dicen qué pasó con la plata («Recibiste una transferencia…», «Tipo: débito»), sin lo que cambia de un aviso a otro. Muy por
     * debajo de los datos está la letra menuda y la publicidad del banco, que cambia: de ahí solo cuenta lo que diga que no terminó.
     *
     * @param  array<string, array{0: int, 1: int}>  $fields
     * @return list<string>
     */
    public function moneyLines(array $fields = []): array
    {
        $out = [];
        $until = $fields === [] ? PHP_INT_MAX : self::NEAR + max(array_map(fn (array $f): int => $this->line($f[1]) ?? 0, array_values($fields)));
        for ($line = 0; $line <= $this->lastLine(); $line++) {
            $said = implode(' ', array_map(fn (array $i): string => $i[0][0] === '@' && $i[0] !== '@payer' ? '#' : $i[0], $this->items($line, $fields)));
            $said = (string) preg_replace('/#(?: #)+/', '#', $said);
            if ($said !== '' && ($line <= $until ? MoneyWords::roots($said) !== [] : MoneyWords::halts($said))) {
                $out[] = $said;
            }
        }

        return array_values(array_unique($out));
    }

    /** @param array<string, array{0: int, 1: int}> $fields */
    public function subject(array $fields = []): string
    {
        return implode(' ', array_map(fn (array $i): string => $i[0], $this->items(0, $fields)));
    }

    /** ¿Va pegado a otro número de la misma línea? «15:42» sigue a «24/12/2026»: el dato empieza antes. */
    public function continuesNumber(int $at): bool
    {
        if (! $this->tokens[$at]->varies()) {
            return false;
        }
        for ($i = $at - 1; $this->beside($i, $at) && in_array($this->tokens[$i]->type, [NoticeToken::MARK, NoticeToken::CURRENCY], true);) {
            $i--;
        }

        return $this->beside($i, $at) && $this->tokens[$i]->varies();
    }

    /** @return int|null en qué línea está */
    public function line(int $at): ?int
    {
        return isset($this->tokens[$at]) ? $this->tokens[$at]->line : null;
    }

    /** @return list<int> los números que pueden ser un valor */
    public function amounts(): array
    {
        $out = [];
        foreach ($this->tokens as $i => $token) {
            if ($token->type === NoticeToken::NUMBER && NoticeAmount::readings($token->text) !== [] && ($this->currencies($i) !== [] || ! $this->inDate($i))) {
                $out[] = $i;
            }
        }

        return $out;
    }

    /** ¿Dice que entró plata, y cuánta? Así se sabe si vale la pena preguntar por uno que no se conoce. */
    public function soundsLikeIncome(): bool
    {
        foreach ($this->amounts() as $i) {
            if ($this->currencies($i) !== [] || preg_match('/[.,]\d/', $this->tokens[$i]->text) === 1) {
                foreach ($this->moneyLines() as $line) {
                    if (MoneyWords::comesIn($line)) {
                        return true;
                    }
                }

                return false;
            }
        }

        return false;
    }

    /** ¿Lo escribió un banco? Lo que dice un aviso y no diría una persona que cuenta que ya pagó. */
    public function soundsLikeBank(): bool
    {
        $said = ' '.implode(' ', array_map(fn (NoticeToken $t): string => $t->fold, $this->tokens)).' ';
        $signs = 0;
        foreach ([' cuenta ', ' referencia ', ' (?:transaccion|operacion|movimiento) ', ' (?:banco|entidad|billetera) ', ' (?:comprobante|clave de rastreo|numero de aprobacion) ', ' fecha ', ' saldo ',
            ' (?:no responda|no respondas|no contestes|linea de atencion|canales de atencion) ', ' \* \d{3,}| terminada en '] as $sign) {
            $signs += preg_match('/'.$sign.'/', $said);
        }

        return $signs >= 3;
    }

    private function lastLine(): int
    {
        return $this->tokens === [] ? 0 : $this->tokens[count($this->tokens) - 1]->line;
    }

    /** ¿Ese número es parte de una fecha, una hora o una cuenta tapada? */
    private function inDate(int $at): bool
    {
        foreach ([$at - 1, $at + 1] as $i) {
            if ($this->beside($i, $at) && in_array($this->tokens[$i]->text, ['/', '-', ':', '*', '#'], true) && ! ($this->tokens[$i]->text === ':' && $i < $at)) {
                return true;
            }
        }
        $before = $at >= 2 && $this->beside($at - 2, $at) && $this->tokens[$at - 1]->text === ':' && $this->tokens[$at - 2]->type === NoticeToken::NUMBER;

        return $before || ($this->beside($at + 1, $at) && $this->tokens[$at + 1]->type === NoticeToken::DATE);
    }

    /**
     * Una línea, con lo que cambia tapado.
     *
     * @param  array<string, array{0: int, 1: int}>  $fields
     * @return list<array{0: non-empty-string, 1: int, 2: int}> qué dice y de qué palabra a cuál
     */
    private function items(int $line, array $fields): array
    {
        $out = [];
        foreach ($this->tokens as $i => $token) {
            if ($token->line !== $line) {
                continue;
            }
            $field = null;
            foreach ($fields as $name => [$from, $to]) {
                $field = $i >= $from && $i <= $to ? '@'.$name : $field;
            }
            $field ??= isset($this->hidden[$i]) ? '@payer' : null;
            $item = $field ?? ($token->varies() ? '#' : $token->fold);
            if ($item === '' || ($field === null && in_array($token->type, [NoticeToken::MARK, NoticeToken::CURRENCY], true))) {
                continue;
            }
            $count = count($out);
            [$last, $start] = $out[$count - 1] ?? [null, $i];
            if ($last === $item && ($field !== null || $item === '#')) {
                $out[$count - 1] = [$item, $start, $i];
            } elseif ($item === '#' && $last === 'de' && ($out[$count - 2][0] ?? null) === '#') {
                array_pop($out); // «24 de diciembre de 2026»
                $out[$count - 2] = ['#', $out[$count - 2][1], $i];
            } else {
                $out[] = [$item, $i, $i];
            }
        }

        return array_values($out);
    }

    private static function says(string $item): bool
    {
        return preg_match('/^\p{L}/u', $item) === 1;
    }

    /** @return list<NoticeToken> */
    private static function split(string $line, int $row): array
    {
        if (preg_match_all(self::SPLIT, $line, $m, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $out = [];
        $end = 0;
        foreach ($m[0] as [$text, $at]) {
            $fold = strtolower(Str::ascii($text));
            $out[] = new NoticeToken($text, $fold, self::type($text, $fold), $row, $at > $end);
            $end = $at + strlen($text);
        }
        foreach ($out as $i => $token) {
            // «may» o «mar» son un mes si van con un número.
            if ($token->type === NoticeToken::WORD && preg_match('/^(?:'.self::MONTHS.')$/', $token->fold) === 1 && self::nearNumber($out, $i)) {
                $out[$i] = new NoticeToken($token->text, $token->fold, NoticeToken::DATE, $row, $token->spaced);
            }
        }

        return $out;
    }

    /** @param list<NoticeToken> $tokens */
    private static function nearNumber(array $tokens, int $at): bool
    {
        foreach ([-1, 1] as $way) {
            for ($i = $at + $way, $left = 2; isset($tokens[$i]) && $left > 0; $i += $way, $left--) {
                if ($tokens[$i]->type === NoticeToken::NUMBER) {
                    return true;
                }
                if ($tokens[$i]->fold !== 'de' && $tokens[$i]->type !== NoticeToken::MARK) {
                    break;
                }
            }
        }

        return false;
    }

    private static function type(string $text, string $fold): string
    {
        return match (true) {
            preg_match('/^\d/', $text) === 1 => NoticeToken::NUMBER,
            preg_match('/^[ap]\s?\.?\s?m\.?$/', $fold) === 1, preg_match('/^(?:'.self::DAYS.')$/', $fold) === 1 => NoticeToken::DATE,
            NoticeAmount::isCurrency($fold) => NoticeToken::CURRENCY,
            preg_match('/^\p{L}/u', $text) === 1 => preg_match('/\d/', $text) === 1 ? NoticeToken::CODE : NoticeToken::WORD,
            default => NoticeToken::MARK,
        };
    }
}
