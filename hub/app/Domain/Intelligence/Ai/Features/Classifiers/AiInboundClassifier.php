<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\Classifiers;

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Inbox\Data\InboundClassification;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Support\OptOutWords;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Clasificador de entrantes con IA (inteligencia.md §6.6, el modelo rápido):
 * intención (compra, soporte, queja, baja, personal u otra), sentimiento y confianza. Las
 * palabras de baja ya las resolvió `InboundHandler`; la IA cubre las variantes
 * («ya no me manden nada», «borren mi número»). Desde el lote 0.4.2 lee el mensaje con su
 * contexto (`ClassificationContext`: las últimas líneas de la conversación sin correos ni
 * teléfonos y hechos del contacto sin su nombre) para no tomar a un familiar o amigo por un
 * cliente. Un contacto marcado como no comercial no se clasifica con IA: es `personal`. Sin
 * IA disponible, o si falla, responde el clasificador por palabras.
 */
final class AiInboundClassifier implements InboundClassifier
{
    public function __construct(private readonly AiGateway $ai, private readonly HeuristicInboundClassifier $heuristic) {}

    public function classify(string $workspaceId, string $text, ?ClassificationContext $context = null): InboundClassification
    {
        $fallback = $this->heuristic->classify($workspaceId, $text, $context);
        $marked = $context !== null && is_string($context->contact['relacion'] ?? null);
        if ($fallback->optOut() || trim($text) === '' || ($marked && $fallback->intent === 'personal') || ! $this->ai->available($workspaceId)) {
            return $fallback;
        }
        // La bandeja y el oyente de bajas clasifican el mismo entrante: una sola llamada al modelo.
        $key = RedisKey::for($workspaceId, 'ai:inbound:'.md5($text).($context !== null ? ':'.$context->fingerprint() : ''));
        $cached = Cache::get($key);
        if (is_array($cached) && isset($cached['intent'], $cached['sentiment'], $cached['confidence'])) {
            return new InboundClassification($cached['intent'], $cached['sentiment'], (float) $cached['confidence'], 'ai', self::flag($cached['waits'] ?? null));
        }
        try {
            $result = $this->ai->generate(AiRequest::ask($workspaceId, 'inbound_classifier', self::system(), self::prompt($text, $context), self::schema()));
            $json = $result->json ?? [];
            $intent = in_array($json['intent'] ?? null, InboundClassification::INTENTS, true) ? (string) $json['intent'] : null;
            $sentiment = in_array($json['sentiment'] ?? null, InboundClassification::SENTIMENTS, true) ? (string) $json['sentiment'] : null;
            if ($intent === null || $sentiment === null || $result->refused()) {
                return $fallback;
            }

            // Una frase dudosa («no más», «cancelar») no es una baja aunque el modelo la lea así (0.75.0, `OptOutWords`).
            if ($intent === 'optout' && OptOutWords::vague($text)) {
                $intent = 'other';
            }
            /** @var 'purchase'|'support'|'complaint'|'optout'|'personal'|'other' $intent */
            /** @var 'positive'|'neutral'|'negative' $sentiment */
            $classification = new InboundClassification($intent, $sentiment, max(0.0, min(1.0, (float) ($json['confidence'] ?? 0))), 'ai', self::flag($json['waits'] ?? null));
            Cache::put($key, $classification->toArray(), now()->addMinutes(10));

            return $classification;
        } catch (AiUnavailable) {
            return $fallback;
        }
    }

    public static function system(): string
    {
        return 'Clasificas el último mensaje que una persona le escribe por WhatsApp, Messenger o Instagram al número de un negocio de Latinoamérica '
            .'(una tienda en línea o un negocio de servicios). Muchas veces el número también lo usa el dueño para hablar con su familia y sus amigos: '
            .'no toda conversación es de un cliente. Te paso el mensaje, las últimas líneas de la conversación y lo que se sabe del contacto. '
            .'intent: purchase (quiere comprar o contratar: pregunta precio, disponibilidad, stock, envío, cotización, citas o medios de pago de lo que vende el negocio), '
            .'support (un pedido, una compra o una cita que ya hizo: cambios, garantías, facturas, seguimiento), complaint (queja o reclamo), '
            .'optout (pide que no le escriban más, que lo saquen de la lista o que borren su número; no lo es si solo dice «no» a una pregunta, ni un «no más», «para» o «cancelar» sueltos, ni si quiere cancelar un pedido, un plan o un servicio), '
            .'personal (charla de familia, amigos o conocidos: saludos sin pedir nada del negocio, planes, cariño, bromas, favores personales, '
            .'«¿cómo estás?», «nos vemos», «ya llegué»; también si el contacto está marcado como familia, equipo o proveedor), other (no se sabe). '
            .'Un saludo solo («hola», «buenas», «¿cómo estás?») de alguien sin historia es other, no purchase ni personal. Nombrar a un familiar o un día '
            .'no la hace personal: «busco un regalo para mi mamá», «la cita es para mi hermana» o «¿atienden el sábado?» son de un cliente. Un «¿cuánto vale?» dentro de una charla familiar sobre algo '
            .'que no vende el negocio es personal. Si el contacto ya compró o pidió una cotización y vuelve a preguntar por algo del negocio, es purchase o support. '
            .'sentiment: positive, neutral o negative. confidence: de 0 a 1, qué tan seguro estás de la intención; usa menos de 0,7 si es ambiguo. '
            .'waits: true si la persona espera que el negocio le responda o haga algo: preguntó o pidió algo, contestó lo que le preguntaron, aceptó lo que le ofrecieron, mandó un dato, '
            .'se queja, dice que queda atenta, o el negocio quedó de confirmarle o enviarle algo y todavía no lo hizo; cuenta también lo que escribió antes y sigue sin respuesta. '
            .'false solo si se despide, da las gracias, dice que recibió o entendió, o cuenta que ya lo resolvió, y no queda nada por decirle ni por hacer. Ante la duda, true.';
    }

    private static function flag(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    /** El mensaje con su contexto, sin nombres, correos ni teléfonos. */
    private static function prompt(string $text, ?ClassificationContext $context): string
    {
        $parts = [];
        if ($context !== null && $context->contact !== []) {
            $parts[] = 'Lo que se sabe del contacto: '.json_encode($context->contact, JSON_UNESCAPED_UNICODE);
        }
        if ($context !== null && $context->lines !== []) {
            $parts[] = "Últimas líneas de la conversación (antes del mensaje):\n".implode("\n", array_map(fn (array $l) => $l['from'].': '.$l['text'], $context->lines));
        }
        $parts[] = 'Mensaje: '.mb_substr((string) PiiScrubber::scrub($text), 0, 1500);

        return implode("\n\n", $parts);
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'intent' => ['type' => 'string', 'enum' => InboundClassification::INTENTS],
                'sentiment' => ['type' => 'string', 'enum' => InboundClassification::SENTIMENTS],
                'confidence' => ['type' => 'number'],
                'waits' => ['type' => 'boolean'],
            ],
            'required' => ['intent', 'sentiment', 'confidence', 'waits'],
            'additionalProperties' => false,
        ];
    }
}
