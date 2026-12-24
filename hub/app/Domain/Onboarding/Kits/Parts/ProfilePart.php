<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Knowledge\Actions\SaveAgentProfile;
use App\Domain\Onboarding\Kits\Kit;
use App\Domain\Onboarding\Kits\KitAnswers;
use App\Domain\Onboarding\Kits\KitQuestions;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;

/**
 * Los datos de «Completa estos 7 datos» en la ficha del agente (0.89.0). No sale en la lista: corre siempre, porque lo que la persona
 * escribió no depende de las casillas.
 *
 * - Todo va al **borrador** de la ficha. Un dato solo en su parte se escribe tal cual; si la parte reúne varios, en un renglón
 *   «Etiqueta: …».
 * - Lo que el negocio ya tenía escrito se queda y lo nuevo va al final. Solo se reemplaza lo que la persona vio completo en el
 *   formulario y reescribió (`KitRun::rewrites`), y lo de antes se guarda para deshacer.
 * - Un dato vacío queda como pregunta del agente en «Por revisar», salvo que esa parte de la ficha ya diga algo del negocio.
 */
final class ProfilePart extends KitPart
{
    public const KEY = 'profile';

    public function __construct(private readonly SaveAgentProfile $save, private readonly KitQuestions $questions) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'ai_agent';
    }

    public function items(KitRun $run): array
    {
        return [];
    }

    public function apply(KitRun $run): array
    {
        $before = $run->agent()->profileTexts();
        $texts = $before;
        foreach ($run->kit->blanks as $blank) {
            $texts[$blank['profile']] = $this->write($run, $blank, $texts[$blank['profile']] ?? '');
        }
        $this->store($run, $before, $texts);
        foreach ($run->kit->blanks as $blank) {
            $value = $run->values[$blank['key']];
            if ($value !== '') {
                $this->questions->answered($run, $blank['question'], $value, 'profile:'.$blank['profile']);
            } elseif ($this->ownText($run, $blank['profile'], $texts[$blank['profile']] ?? '') === '') {
                $this->questions->ask($run, self::KEY, 'ask:'.$blank['key'], $blank['question'], 'profile', 'profile:'.$blank['profile'], self::why($run->kit, $blank['key']));
            }
        }

        return [];
    }

    public function undo(KitRun $run, array $entries): array
    {
        $before = $run->agent()->profileTexts();
        $texts = $before;
        $kept = [];
        foreach ($entries as $entry) {
            if ($entry['type'] === 'question') {
                $this->questions->withdraw((string) $entry['id']);

                continue;
            }
            $part = (string) $entry['id'];
            $mine = $this->mine($run, $entry['item']);
            if ($mine !== null && self::has($texts[$part] ?? '', $mine['line'])) {
                $texts[$part] = self::swap($texts[$part], $mine['line'], $mine['was']);
            } else {
                $kept[] = $run->kit->blank($entry['item'])['label'] ?? $entry['item'];
            }
        }
        $this->store($run, $before, $texts);

        return $kept;
    }

    /**
     * El texto de esa parte de la ficha con el dato puesto.
     *
     * @param  array{key: string, label: string, question: string, example: string, profile: string}  $blank
     */
    private function write(KitRun $run, array $blank, string $text): string
    {
        $key = $blank['key'];
        if ($run->known[$key]['source'] === 'hours') {
            return $text;
        }
        $line = self::line($run->kit, $blank, $run->values[$key]);
        $mine = $this->mine($run, $key);
        if ($mine !== null && self::has($text, $mine['line'])) {
            if ($line !== $mine['line']) {
                $this->remember($run, $blank, $line, $mine['was']);
                $text = self::swap($text, $mine['line'], $line);
            }

            return $text;
        }
        // La escribió el oficio y alguien la cambió después en el estudio: manda lo de la persona, salvo que lo vuelva a escribir aquí.
        if ($line === '' || ($mine !== null && ! isset($run->typed[$key])) || self::has($text, $line) || self::has($text, $run->values[$key])) {
            return $text;
        }
        $seen = $run->rewrites($key) ? (KitAnswers::alone($run->kit, $blank['profile']) ? $text : self::line($run->kit, $blank, $run->known[$key]['value'])) : '';
        if ($seen !== '' && self::has($text, $seen)) {
            $this->remember($run, $blank, $line, $seen);

            return self::swap($text, $seen, $line);
        }
        $this->remember($run, $blank, $line, '');

        return trim($text."\n".$line);
    }

    /**
     * @param  array<string, string>  $before
     * @param  array<string, string>  $texts
     */
    private function store(KitRun $run, array $before, array $texts): void
    {
        $changed = array_filter($texts, fn (string $text, string $part): bool => $text !== ($before[$part] ?? ''), ARRAY_FILTER_USE_BOTH);
        if ($changed !== []) {
            $base = [];
            foreach (array_keys($changed) as $part) {
                $base[$part] = $before[$part] ?? '';
            }
            $this->save->handle($run->workspace, $changed, $run->userId, draft: true, base: ['profile' => $base]);
            $run->agentChanged();
        }
    }

    /** @param  array{key: string, label: string, question: string, example: string, profile: string}  $blank */
    private static function line(Kit $kit, array $blank, string $value): string
    {
        if ($value === '') {
            return '';
        }

        return KitAnswers::alone($kit, $blank['profile']) ? $value : $blank['label'].': '.str_replace("\n", '; ', $value);
    }

    /** @return array{line: string, was: string}|null lo que escribió el oficio de ese dato y lo que había antes */
    private function mine(KitRun $run, string $key): ?array
    {
        $before = $run->ledger->before(self::KEY, $key);

        return is_array($before) ? ['line' => (string) ($before['line'] ?? ''), 'was' => (string) ($before['was'] ?? '')] : null;
    }

    /** @param  array{key: string, label: string, question: string, example: string, profile: string}  $blank */
    private function remember(KitRun $run, array $blank, string $line, string $was): void
    {
        if ($line === '') {
            $run->ledger->forget(self::KEY, $blank['key']);

            return;
        }
        $run->ledger->put(self::KEY, $blank['key'], self::KEY, $blank['profile'], KitText::hash($line));
        $run->ledger->remember(self::KEY, $blank['key'], ['line' => $line, 'was' => $was]);
    }

    /** Lo que esa parte dice sin lo que escribió este oficio. */
    private function ownText(KitRun $run, string $part, string $text): string
    {
        foreach ($run->kit->blanks as $blank) {
            $mine = $blank['profile'] === $part ? $this->mine($run, $blank['key']) : null;
            $text = $mine !== null ? self::swap($text, $mine['line'], '') : $text;
        }

        return trim($text);
    }

    /** Para qué sirve el dato: la primera pregunta de un cliente que lo necesita. */
    private static function why(Kit $kit, string $key): string
    {
        foreach ($kit->faqs as $faq) {
            if ($faq['answer'] !== null && in_array($key, KitText::blanksIn($faq['answer']), true)) {
                return __('kits.why.answers', ['question' => $faq['question']]);
            }
        }

        return __('kits.why.profile');
    }

    /** ¿Está ese bloque en el texto, en sus propios renglones? */
    private static function has(string $text, string $block): bool
    {
        return $block !== '' && str_contains("\n{$text}\n", "\n{$block}\n");
    }

    private static function swap(string $text, string $old, string $new): string
    {
        $at = $old !== '' ? strpos("\n{$text}\n", "\n{$old}\n") : false;
        if ($at === false) {
            return $text;
        }
        if ($new !== '') {
            return substr_replace($text, $new, $at, strlen($old));
        }

        // Sin dejar un renglón vacío donde estaba.
        return $at > 0 ? substr_replace($text, '', $at - 1, strlen($old) + 1) : ltrim(substr($text, strlen($old)), "\n");
    }
}
