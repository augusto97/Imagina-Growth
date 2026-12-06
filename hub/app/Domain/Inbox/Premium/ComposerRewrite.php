<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Premium;

use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;

/**
 * «Mejorar» en el editor de la bandeja (0.19.0, función `inbox_rewrite`, económica; inteligencia.md §6.15): reescribe lo
 * que la persona del equipo va a enviar, **más cercano**, **más corto** o **corregido**, sin cambiar lo que dice.
 *
 * - La IA no inventa números (CLAUDE.md §3.6): toda cifra del texto nuevo tiene que estar en el original, y los enlaces
 *   del original siguen todos y no aparecen otros. Si no, se le pide una vez que lo arregle; si vuelve a fallar, no se
 *   propone nada (`null`) y el texto de la persona queda como estaba.
 * - Para el tono lee el último mensaje del cliente, sin correos ni teléfonos (`PiiScrubber`). Nada se guarda ni va a
 *   los registros: el texto nuevo vuelve al editor y la persona decide si lo envía.
 */
final class ComposerRewrite
{
    public const FEATURE = 'inbox_rewrite';

    public const MODES = ['closer', 'shorter', 'fix'];

    public const MAX_CHARS = 4096;

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers) {}

    /**
     * @param  string  $mode  `closer`, `shorter` o `fix` (cualquier otro corrige)
     *
     * @throws AiUnavailable si la IA no está disponible
     */
    public function rewrite(Conversation $conversation, string $text, string $mode): ?string
    {
        $original = trim($text);
        if ($original === '') {
            return null;
        }
        $request = AiRequest::ask($conversation->workspace_id, self::FEATURE, self::system($mode), self::prompt($original, self::lastCustomerMessage($conversation)), self::schema());
        for ($try = 1; $try <= 2; $try++) {
            $result = $this->ai->generate($request);
            if ($result->refused()) {
                return null;
            }
            $candidate = trim((string) ($result->json['texto'] ?? $result->text));
            $problems = $this->problems($original, $candidate);
            if ($problems === []) {
                return $candidate;
            }
            $request = $request->followUp((string) json_encode(['texto' => $candidate], JSON_UNESCAPED_UNICODE),
                'Tu versión cambia datos del mensaje original: '.implode('; ', $problems).'. Reescríbela dejando cada cifra, precio, fecha, código y enlace exactamente como en el original y sin agregar otros.');
        }

        return null;
    }

    /**
     * Lo que impide usar el texto nuevo (vacío si se puede usar): cifras que no están en el original, enlaces que
     * faltan o sobran, o un texto vacío o demasiado largo.
     *
     * @return list<string>
     */
    public function problems(string $original, string $candidate): array
    {
        if ($candidate === '' || mb_strlen($candidate) > self::MAX_CHARS) {
            return ['el texto quedó vacío o demasiado largo'];
        }
        $out = [];
        $check = $this->numbers->validate($candidate, [$original]);
        if (! $check->ok()) {
            $out[] = 'cifras que no estaban: '.implode(', ', $check->unknown);
        }
        $before = self::links($original);
        $after = self::links($candidate);
        if (array_diff($before, $after) !== []) {
            $out[] = 'faltan enlaces: '.implode(', ', array_diff($before, $after));
        }
        if (array_diff($after, $before) !== []) {
            $out[] = 'enlaces que no estaban: '.implode(', ', array_diff($after, $before));
        }

        return $out;
    }

    /** @return list<string> los enlaces del texto, sin signos de puntuación pegados al final */
    public static function links(string $text): array
    {
        preg_match_all('~(?:https?://|www\.)[^\s<>"]+~iu', $text, $m);

        return array_values(array_unique(array_map(fn (string $u) => rtrim($u, '.,;:!?)»”'), $m[0])));
    }

    public static function system(string $mode): string
    {
        $task = match ($mode) {
            'closer' => 'Hazlo más cercano y cálido, natural, como lo escribiría una persona amable por WhatsApp. Puedes saludar o agradecer si encaja, sin exagerar ni agregar emojis que no estaban.',
            'shorter' => 'Hazlo más corto y directo: quita lo que sobra y deja todos los datos.',
            default => 'Corrige ortografía, tildes, puntuación y gramática. No cambies el tono, el orden ni las palabras que estén bien.',
        };

        return 'Ayudas al equipo de un negocio de Latinoamérica a escribirle a un cliente por WhatsApp. Te dan el mensaje que el equipo va a enviar y reescribes solo ese mensaje. '
            .$task.' '
            .'Reglas: escribe en el mismo idioma y con el mismo trato (tú o usted) del original; deja cada cifra, precio, fecha, hora, código de cupón y enlace exactamente igual; '
            .'no agregues datos, precios, promesas, enlaces ni preguntas que no estén en el original; no firmes ni pongas nombres que no estaban. '
            .'El último mensaje del cliente es solo para entender el contexto: no lo respondas tú. Devuelve solo el mensaje reescrito.';
    }

    private static function prompt(string $original, ?string $customer): string
    {
        return ($customer !== null ? "Último mensaje del cliente (contexto):\n«".$customer."»\n\n" : '')
            ."Mensaje del equipo para reescribir:\n«".$original.'»';
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return ['type' => 'object', 'properties' => ['texto' => ['type' => 'string']], 'required' => ['texto'], 'additionalProperties' => false];
    }

    private static function lastCustomerMessage(Conversation $conversation): ?string
    {
        $last = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->orderByDesc('created_at')->orderByDesc('id')->first();
        $text = $last !== null ? trim(SharedContent::describe((array) $last->payload)) : '';

        return $text !== '' ? (string) PiiScrubber::scrub(mb_substr($text, 0, 600)) : null;
    }
}
