<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Data;

use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionWords;

/**
 * Un asunto mientras `GroupAgentFrictions` junta los chats (0.89.0): el de una pregunta que ya existe o uno nuevo. Con suficientes chats queda
 * en su pregunta (`AgentQuestion`).
 */
final class FrictionTheme
{
    /** @var list<FrictionSignal> */
    public array $signals = [];

    /**
     * @param  string  $name  qué no sabe, para completar «la IA no sabe…»; vacío si no tiene
     * @param  string  $text  lo que se le pregunta al dueño
     * @param  string  $situation  la pregunta como la hace un cliente
     * @param  string  $target  dónde queda la respuesta (`faq` o `profile:<parte>`)
     */
    public function __construct(
        public readonly ?AgentQuestion $question = null,
        public string $name = '',
        public readonly string $text = '',
        public readonly string $situation = '',
        public readonly string $target = 'faq',
    ) {}

    public static function of(AgentQuestion $question): self
    {
        return new self($question, (string) $question->theme, $question->question, $question->situation(), $question->target);
    }

    /** @param list<FrictionSignal> $signals */
    public function add(array $signals): void
    {
        array_push($this->signals, ...$signals);
    }

    /** Chats distintos. */
    public function chats(): int
    {
        return self::count($this->signals);
    }

    /** @param array<int, FrictionSignal> $signals */
    public static function count(array $signals): int
    {
        return count(array_unique(array_map(fn (FrictionSignal $s): string => $s->chat, $signals)));
    }

    /** @return list<string> */
    public function turns(): array
    {
        return array_map(fn (FrictionSignal $s): string => $s->turn, $this->signals);
    }

    /** @return list<list<string>> las formas de decirlo, en palabras que se comparan */
    public function words(): array
    {
        return FrictionWords::forms($this->situation, $this->name, $this->question !== null ? $this->text : '');
    }

    /**
     * Cómo lo preguntan los clientes: la forma que más se repite y, si ninguna, la más corta que se entienda sola. Una cifra que dijo una sola
     * persona puede ser su dirección o su pedido: esa no se muestra.
     */
    public function label(): string
    {
        if ($this->situation !== '') {
            return $this->situation;
        }
        $times = [];
        foreach ($this->signals as $signal) {
            $text = $signal->asks;
            if (mb_strlen($text) <= 120 && FrictionWords::comparable($text) && ! str_contains($text, '[') && ! str_contains($text, ' / ')) {
                $times[$text] = ($times[$text] ?? 0) + 1;
            }
        }
        $times = array_filter($times, fn (int $n, string $text): bool => $n > 1 || preg_match('/\d/', $text) !== 1, ARRAY_FILTER_USE_BOTH);
        if ($times !== []) {
            uksort($times, fn (string $a, string $b): int => [$times[$b], mb_strlen($a)] <=> [$times[$a], mb_strlen($b)]);

            return (string) array_key_first($times);
        }
        foreach ($this->signals as $signal) {
            foreach ($signal->queries as $query) {
                if (preg_match('/[\d\[]/', $query) !== 1) {
                    return mb_substr($query, 0, 160);
                }
            }
        }

        return '';
    }
}
