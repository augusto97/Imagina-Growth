<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Trials;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Says\AskSays;
use App\Domain\Inbox\Says\Quote;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Intelligence\Ai\Support\UntrustedText;

/** Prueba una idea con varios chats en una sola pregunta (0.93.0), con las mismas reglas y la misma revisión de la frase que al leerlos de verdad. */
final class AskTrial
{
    /** Chats por pregunta. */
    public const BATCH = 24;

    /** Letras por pregunta: un mensaje larguísimo no deja sin lugar a los demás. */
    private const LETTERS = 14000;

    private const EACH = 1800;

    public function __construct(private readonly AiGateway $ai) {}

    /**
     * Cuántos de estos caben en una pregunta.
     *
     * @param  list<list<array{id: string, text: string}>>  $groups
     */
    public static function fits(array $groups): int
    {
        $letters = 0;
        foreach (array_slice($groups, 0, self::BATCH) as $i => $items) {
            $letters += min(self::EACH, array_sum(array_map(fn (array $m): int => mb_strlen($m['text']), $items)));
            if ($i > 0 && $letters > self::LETTERS) {
                return $i;
            }
        }

        return min(count($groups), self::BATCH);
    }

    /**
     * @param  list<list<array{id: string, text: string}>>  $groups  los mensajes seguidos de cada persona
     * @param  list<Contact|null>  $contacts
     * @return array<int, array{0: string, 1: int, 2: int}> los que lo dicen: el lugar en la lista → [mensaje, desde, largo]
     *
     * @throws AiUnavailable
     */
    public function handle(string $workspaceId, string $phrase, array $groups, array $contacts): array
    {
        $lines = [];
        foreach ($groups as $i => $items) {
            $text = mb_substr(implode(' / ', array_map(fn (array $m): string => $m['text'], $items)), 0, self::EACH);
            $lines[] = ($i + 1).'. '.trim((string) preg_replace('/\s+/u', ' ', PiiScrubber::chat(UntrustedText::clean($text), $contacts[$i] ?? null)));
        }
        $prompt = "Ideas:\nf1: {$phrase}\n\nLo que escribieron varios clientes, uno por número:\n".implode("\n", $lines);
        $result = $this->ai->generate(new AiRequest($workspaceId, AskSays::FEATURE, self::system(), [['role' => 'user', 'content' => UntrustedText::clean($prompt)]], self::schema(), maxTokens: 1500));
        if ($result->refused()) {
            return [];
        }
        if ($result->cut() || ! is_array($result->json['dice'] ?? null)) {
            throw new AiUnavailable('invalid');
        }
        $out = [];
        foreach ($result->json['dice'] as $row) {
            $i = is_array($row) && is_numeric($row['cliente'] ?? null) ? (int) $row['cliente'] - 1 : -1;
            if (! isset($groups[$i]) || isset($out[$i]) || ! is_string($row['cita'] ?? null)) {
                continue;
            }
            foreach (array_reverse($groups[$i]) as $item) {
                $place = Quote::find($item['text'], $row['cita']);
                if ($place !== null && Quote::holds($item['text'], $place, $phrase)) {
                    $out[$i] = [$item['id'], $place['at'], $place['length']];
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Otras formas en que lo diría un cliente, para encontrar primero los chats que se parecen. [] si la IA no pudo.
     *
     * @return list<string>
     */
    public function ways(string $workspaceId, string $phrase): array
    {
        $result = $this->ai->generate(AiRequest::ask($workspaceId, AskSays::FEATURE,
            'Te paso una idea que un cliente le puede decir a un negocio de Latinoamérica por chat. En `formas` escribe entre 8 y 15 maneras cortas en que la escribiría de verdad, '
            .'con palabras distintas: con otras palabras, mal escrita, con modismos de Colombia, México y Venezuela. De 2 a 6 palabras cada una, sin nombres ni cifras.', 'Idea: '.$phrase, [
                'type' => 'object',
                'properties' => ['formas' => ['type' => 'array', 'items' => ['type' => 'string']]],
                'required' => ['formas'],
                'additionalProperties' => false,
            ]));

        return $result->refused() || $result->cut() ? [] : array_slice(array_values(array_filter((array) ($result->json['formas'] ?? []), is_string(...))), 0, 20);
    }

    private static function system(): string
    {
        return AskSays::system()."\n\nEsta vez son varios clientes, cada uno con su número, y lo que un cliente escribió en mensajes seguidos va separado con «/». "
            .'Mira a cada uno por separado: en cada fila de `dice` va su número (`cliente`), `cita` e `idea`.';
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['dice' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => ['cliente' => ['type' => 'integer'], 'cita' => ['type' => 'string'], 'idea' => ['type' => 'string']],
                'required' => ['cliente', 'cita', 'idea'],
                'additionalProperties' => false,
            ]]],
            'required' => ['dice'],
            'additionalProperties' => false,
        ];
    }
}
