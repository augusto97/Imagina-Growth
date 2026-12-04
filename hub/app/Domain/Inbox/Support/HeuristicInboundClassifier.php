<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Inbox\Data\InboundClassification;
use App\Domain\Messaging\Inbound\InboundHandler;
use Illuminate\Support\Str;

/**
 * Clasificación por palabras, sin IA: la baja usa las mismas palabras que `InboundHandler`; lo demás busca frases
 * claras. Desde el lote 0.4.2 la compra pide una frase inequívoca («cuánto cuesta», «precio», «cotización», «quiero
 * comprar», «tienen disponible»…), no palabras de todos los días («vale», «quiero», «tienen», «cuánto» solos marcaban
 * compra la charla de un familiar), y suma las señales de una conversación personal (familia, saludos, planes). Las
 * frases se comparan como palabras completas, sin tildes ni signos.
 */
final class HeuristicInboundClassifier implements InboundClassifier
{
    /** Confianza de una compra por una frase clara: alcanza para crear un lead sin IA (ChatLeadListener::MIN_CONFIDENCE). */
    public const PURCHASE_CONFIDENCE = 0.75;

    private const PURCHASE = [
        'cuanto cuesta', 'cuanto cuestan', 'cuanto vale', 'cuanto valen', 'cuanto sale', 'cuanto salen', 'cuanto cobran', 'cuanto cobras',
        'cuanto es el valor', 'que precio', 'el precio', 'los precios', 'precio de', 'precios de', 'que valor', 'valor de', 'tarifa', 'tarifas',
        'cotizacion', 'cotizar', 'una cotizacion', 'presupuesto', 'quiero comprar', 'quisiera comprar', 'quiero pedir', 'quiero encargar',
        'me interesa', 'estoy interesado', 'estoy interesada', 'tienen disponible', 'hay disponible', 'esta disponible', 'estan disponibles',
        'tienen stock', 'hay stock', 'tienen en stock', 'hacen envios', 'hacen envio', 'envian a', 'hacen domicilio', 'domicilio a', 'domicilios',
        'link de pago', 'medios de pago', 'formas de pago', 'como puedo pagar', 'aceptan tarjeta', 'quiero agendar', 'agendar una cita',
        'quiero una cita', 'separar una cita', 'pedir una cita', 'mas informacion', 'mas info', 'informacion sobre', 'informacion del',
        'informacion de', 'catalogo', 'tienen el', 'tienen la', 'venden', 'manejan', 'que servicios', 'el servicio de',
    ];

    private const SUPPORT = ['mi pedido', 'el pedido', 'mi orden', 'numero de guia', 'la guia', 'seguimiento', 'cuando llega', 'no me ha llegado',
        'hacer un cambio', 'cambio de talla', 'devolucion', 'garantia', 'factura', 'mi compra', 'reprogramar', 'mi cita'];

    private const COMPLAINT = ['queja', 'reclamo', 'pesimo', 'mal servicio', 'no ha llegado', 'estafa', 'nunca llego', 'roto', 'danado', 'molesto',
        'inaceptable', 'muy mal'];

    /** Palabras de familia y de cariño: si no hay una frase de compra, es una conversación personal. */
    private const FAMILY = ['mama', 'mami', 'mamita', 'papa', 'papi', 'papito', 'hermano', 'hermana', 'mijo', 'mija', 'mijito', 'mijita', 'tia', 'tio',
        'primo', 'prima', 'abuela', 'abuelo', 'abue', 'suegra', 'suegro', 'cunado', 'cunada', 'mi amor', 'amorcito', 'bebe', 'te amo', 'te quiero',
        'besos', 'besitos', 'un abrazo', 'feliz cumpleanos', 'feliz cumple', 'mi vida'];

    /** Charla social y planes: señal más débil, cuenta junto con el contexto. */
    private const SOCIAL = ['como estas', 'como vas', 'como te fue', 'que mas', 'que hubo', 'quiubo', 'que tal todo', 'nos vemos', 'ya llegue', 'ya voy',
        'ya sali', 'en la casa', 'para almorzar', 'el almuerzo', 'la cena', 'el sabado', 'el domingo', 'este finde', 'jaja', 'jajaja', 'jajajaja',
        'parce', 'parcero', 'compa', 'llamame', 'te llamo', 'buen viaje', 'que descanses', 'buenas noches mi', 'cuidate'];

    private const POSITIVE = ['gracias', 'excelente', 'genial', 'perfecto', 'me encanto', 'super'];

    public function classify(string $workspaceId, string $text, ?ClassificationContext $context = null): InboundClassification
    {
        if (InboundHandler::unsubscribeKeyword($text) !== null) {
            return new InboundClassification('optout', 'neutral', 0.95, 'heuristic');
        }
        $t = self::normalize($text);
        $has = fn (array $phrases): bool => collect($phrases)->contains(fn (string $p) => str_contains($t, ' '.$p.' '));
        $relationship = is_string($context?->contact['relacion'] ?? null) ? $context->contact['relacion'] : null;

        [$intent, $confidence] = match (true) {
            in_array($relationship, ContactRelationship::NON_BUSINESS, true) => ['personal', 0.9],
            $has(self::COMPLAINT) => ['complaint', 0.6],
            $has(self::SUPPORT) => ['support', 0.6],
            $has(self::PURCHASE) => ['purchase', self::PURCHASE_CONFIDENCE],
            $has(self::FAMILY) => ['personal', 0.75],
            $has(self::SOCIAL) => ['personal', 0.55],
            default => ['other', 0.3],
        };
        $sentiment = $intent === 'complaint' ? 'negative' : ($has(self::POSITIVE) ? 'positive' : 'neutral');

        return new InboundClassification($intent, $sentiment, $confidence, 'heuristic');
    }

    /** Minúsculas, sin tildes ni signos y con espacios en los bordes, para comparar frases completas. */
    private static function normalize(string $text): string
    {
        $ascii = strtolower(Str::ascii($text));

        return ' '.trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', $ascii))).' ';
    }
}
