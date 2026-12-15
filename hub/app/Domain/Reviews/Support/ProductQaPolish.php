<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Support;

use App\Domain\Inbox\Premium\ComposerRewrite;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;

/**
 * «Pulir con IA» una pregunta del chat y su respuesta para la ficha del producto (0.56.0, función `qa_polish`,
 * económica; modulos.md M15). Lo que dijo un cliente se vuelve una pregunta frecuente que sirve a cualquiera:
 *
 * - sin nombres, teléfonos, correos, direcciones, números de pedido ni precios (el precio cambia; la ficha ya lo dice);
 * - la IA no inventa cifras (CLAUDE.md §3.6): toda cifra tiene que estar en el original, y no agrega enlaces;
 * - si el texto todavía trae un correo, un teléfono, un precio o un número de pedido, se le pide una vez que lo quite; si
 *   vuelve a fallar, no se propone nada (`null`). Nada se guarda aquí: la persona revisa y guarda.
 */
final class ProductQaPolish
{
    public const FEATURE = 'qa_polish';

    /** Un precio («$85.000», «85.000 pesos», «COP 85000»). */
    private const PRICE = '/(\$\s?\d|\b\d[\d.,]*\s?(pesos|cop|mxn|usd|d[oó]lares|bol[ií]vares)\b|\b(cop|mxn|usd|us\$)\s?\d)/iu';

    /** Un número de pedido («pedido 10683», «orden #1234», «#10683»). */
    private const ORDER = '/(\b(pedido|orden|order|compra|factura|gu[ií]a)\s*(n[uú]mero|no\.?|nro\.?|#)?\s*:?\s*#?\d{3,}|#\d{3,})/iu';

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers) {}

    /**
     * @return array{question: string, answer: string}|null
     *
     * @throws AiUnavailable si la IA no está disponible
     */
    public function polish(string $workspaceId, string $question, string $answer, string $product = ''): ?array
    {
        $question = self::scrub(ProductQa::plain($question, 1500));
        $answer = self::scrub(ProductQa::plain($answer, 3000));
        if ($question === '') {
            return null;
        }
        $facts = array_values(array_filter([$question, $answer, $product], fn (string $v) => $v !== ''));
        $request = AiRequest::ask($workspaceId, self::FEATURE, self::system(),
            (string) json_encode(array_filter(['producto' => $product, 'pregunta' => $question, 'respuesta' => $answer], fn (string $v) => $v !== ''), JSON_UNESCAPED_UNICODE),
            self::schema());
        for ($try = 1; $try <= 2; $try++) {
            $result = $this->ai->generate($request);
            if ($result->refused()) {
                return null;
            }
            $out = [
                'question' => ProductQa::plain((string) ($result->json['pregunta'] ?? ''), ProductQa::MAX_QUESTION + 50),
                'answer' => ProductQa::plain((string) ($result->json['respuesta'] ?? ''), ProductQa::MAX_ANSWER + 100),
            ];
            $problems = $this->problems($out, $facts, $answer !== '');
            if ($problems === []) {
                return $out;
            }
            $request = $request->followUp((string) json_encode(['pregunta' => $out['question'], 'respuesta' => $out['answer']], JSON_UNESCAPED_UNICODE),
                'No se puede publicar así: '.implode('; ', $problems).'. Escríbelas otra vez para la ficha, sin datos de la persona, sin precios ni números de pedido y sin cifras que no estén en el original.');
        }

        return null;
    }

    /**
     * Lo que impide publicar el texto pulido (vacío si se puede).
     *
     * @param  array{question: string, answer: string}  $out
     * @param  list<string>  $facts
     * @return list<string>
     */
    public function problems(array $out, array $facts, bool $needsAnswer): array
    {
        if ($out['question'] === '' || mb_strlen($out['question']) > ProductQa::MAX_QUESTION) {
            return ['la pregunta quedó vacía o pasa de '.ProductQa::MAX_QUESTION.' caracteres'];
        }
        if (($needsAnswer && $out['answer'] === '') || mb_strlen($out['answer']) > ProductQa::MAX_ANSWER) {
            return ['la respuesta quedó vacía o pasa de '.ProductQa::MAX_ANSWER.' caracteres'];
        }
        $text = $out['question']."\n".$out['answer'];
        $problems = [];
        $check = $this->numbers->validate($text, $facts);
        if (! $check->ok()) {
            $problems[] = 'cifras que no estaban: '.implode(', ', $check->unknown);
        }
        if (ComposerRewrite::links($text) !== []) {
            $problems[] = 'tiene enlaces';
        }
        if (self::scrub($text) !== $text || str_contains($text, '[correo]') || str_contains($text, '[teléfono]')) {
            $problems[] = 'tiene un correo o un teléfono';
        }
        if (preg_match(self::PRICE, $text) === 1) {
            $problems[] = 'tiene un precio';
        }
        if (preg_match(self::ORDER, $text) === 1) {
            $problems[] = 'tiene un número de pedido';
        }

        return $problems;
    }

    public static function system(): string
    {
        return 'Conviertes una pregunta que un cliente hizo por chat, y la respuesta que le dio la tienda, en una pregunta frecuente para la ficha del producto, que leerá cualquier comprador. '
            .'Reglas: la pregunta, corta y general (hasta '.ProductQa::MAX_QUESTION.' caracteres), como la haría cualquiera; la respuesta, clara y en tercera persona o impersonal (hasta '.ProductQa::MAX_ANSWER.' caracteres), sin saludos ni despedidas; '
            .'quita nombres de personas, teléfonos, correos, direcciones, números de pedido o de guía, fechas de entrega de un pedido y precios; '
            .'si la respuesta solo sirve para esa persona, déjala en lo que sirve a todos; no agregues datos, cifras, promesas ni enlaces que no estén en el original; '
            .'mantén el idioma del original, en español neutro si es español; texto plano, sin emojis. '
            .'Si no hay respuesta, devuelve la respuesta vacía.';
    }

    /** El texto sin correos ni teléfonos (`PiiScrubber`). */
    private static function scrub(string $text): string
    {
        $clean = PiiScrubber::scrub($text);

        return is_string($clean) ? $clean : '';
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return ['type' => 'object', 'properties' => ['pregunta' => ['type' => 'string'], 'respuesta' => ['type' => 'string']], 'required' => ['pregunta', 'respuesta'], 'additionalProperties' => false];
    }
}
