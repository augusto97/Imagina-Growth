<?php

declare(strict_types=1);

namespace App\Domain\Inbox\LostSales;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderItem;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Features\Reactivation\ReactivationWriter;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Services\Leads\Assistant\LeadMessageWriter;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;

/**
 * El mensaje para retomar una venta que se quedó en el chat (0.50.0): los hechos de `ReactivationWriter` (lo último que
 * hablaron y sus compras, sin datos personales) más `motivo` (la causa de `LostSales`) y, si hay, el pedido sin pagar
 * (número, total y productos). Función `reactivation`, económica.
 *
 * **La IA no inventa:** toda cifra debe estar en los hechos (`NarrativeWriter`), un enlace que no esté se quita y un
 * descuento, cupón o «gratis» manda al texto sin IA (aquí nunca hay oferta). El enlace de pago **no** va a la IA: se
 * pega al final del texto, igual con o sin IA, así siempre es el del pedido.
 */
final class LostSaleWriter
{
    private const PROMISE = '/\b(descuentos?|cup[oó]n(es)?|gratis|promoci[oó]n(es)?|rebaja|regalo|2x1|oferta)\b|%/iu';

    public function __construct(private readonly NarrativeWriter $writer) {}

    /**
     * @param  array{cause: string, order_id: string|null}  $lost  la fila de `LostSales`
     * @param  'text'|'template'|'email'  $mode
     * @return array{text: string, source: 'ai'|'fallback', reason: string|null}
     */
    public function write(Workspace $workspace, Contact $contact, array $lost, string $mode, bool $useAi = true): array
    {
        [$facts, $payUrl] = self::facts($workspace, $contact, $lost, $mode);
        $fromAi = false;
        $reason = $useAi ? null : 'not_allowed';
        $text = self::fallback($facts);
        if ($useAi) {
            $request = AiRequest::ask($workspace->id, ReactivationWriter::FEATURE, self::system(), "Hechos (JSON):\n".json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), self::schema());
            $result = $this->writer->write($request, $facts, fn (): string => self::fallback($facts), exact: true, moneyFacts: ReactivationWriter::moneyFacts($facts));
            $written = trim($result->json !== null ? (string) ($result->json['mensaje'] ?? '') : $result->text);
            $written = LeadMessageWriter::onlyKnownLinks($written, $facts);
            $reason = isset($result->validation['fallback_reason']) ? (string) $result->validation['fallback_reason'] : null;
            if ($result->fromAi() && $written !== '' && mb_strlen($written) <= ReactivationWriter::MAX_CHARS * 2 && preg_match(self::PROMISE, $written) !== 1) {
                [$text, $fromAi] = [$written, true];
            } elseif ($result->fromAi()) {
                $reason = 'promise';
            }
        }

        return ['text' => self::finish($text, $payUrl, $mode), 'source' => $fromAi ? 'ai' : 'fallback', 'reason' => $fromAi ? null : $reason];
    }

    /**
     * Los hechos sin datos personales y el enlace de pago del pedido (aparte: no va a la IA).
     *
     * @param  array{cause: string, order_id: string|null}  $lost
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    public static function facts(Workspace $workspace, Contact $contact, array $lost, string $mode): array
    {
        $facts = ReactivationWriter::facts($workspace, $contact, $mode, null, 60);
        $facts['motivo'] = self::reasons()[$lost['cause']] ?? self::reasons()['went_quiet'];
        $payUrl = null;
        $order = $lost['order_id'] !== null ? Order::query()->where('contact_id', $contact->id)->whereKey($lost['order_id'])->first() : null;
        if ($order !== null) {
            $products = OrderItem::query()->where('order_id', $order->id)->limit(5)->pluck('name')->map(fn ($n) => mb_substr((string) $n, 0, 80))->values()->all();
            $facts['pedido_pendiente'] = array_filter([
                'numero' => (string) ($order->number ?? $order->external_id),
                'total' => $order->total_ws !== null ? Decimal::of((string) $order->total_ws) : null,
                'moneda' => $workspace->currency,
                'productos' => $products !== [] ? $products : null,
                'tiene_enlace_de_pago' => is_string($order->pay_url) && $order->pay_url !== '',
            ], fn ($v) => $v !== null);
            $payUrl = is_string($order->pay_url) && str_starts_with($order->pay_url, 'https://') ? $order->pay_url : null;
        }

        return [$facts, $payUrl];
    }

    /** @return array<string, string> lo que pasó, en palabras para la IA */
    public static function reasons(): array
    {
        return [
            'no_reply' => 'El cliente escribió con intención de comprar y nadie del negocio le respondió.',
            'unpaid_order' => 'El cliente hizo un pedido y no lo pagó.',
            'cart_sent' => 'Le armamos un carrito o le mandamos el enlace para comprar y no compró.',
            'slow_reply' => 'Le respondimos tarde y dejó de escribir.',
            'complaint' => 'Tuvo una queja o un problema y no compró.',
            'went_quiet' => 'Preguntó con intención de comprar y dejó de responder.',
        ];
    }

    public static function system(): string
    {
        return 'Escribes, en nombre de un negocio de Latinoamérica, un mensaje para retomar una venta que se quedó a medias en el chat. '
            .'«motivo» dice qué pasó: si nadie le respondió o le respondimos tarde, empieza con una disculpa breve; si no pagó un pedido, ofrécele ayuda para terminarlo; si tuvo una queja, pregunta si quedó resuelta antes de hablar de comprar. '
            .'Retoma lo último que habló («ultima_conversacion») de forma natural, sin copiar sus frases. '
            .'Español neutro, cercano y breve (máximo 350 caracteres), tuteando, en un solo párrafo, sin firmar con nombres de personas, con un emoji como máximo y terminando con una pregunta fácil de responder. '
            .'No inventes precios, descuentos, cupones, regalos, envíos gratis, stock, fechas ni plazos, y no ofrezcas nada que no esté en los hechos. '
            .'Usa solo cifras que estén en los hechos. No pongas enlaces: si hay enlace de pago, el negocio lo agrega al final. No menciones cuánto gastó. '
            .'Devuelve en «resumen» una frase de qué quería comprar (vacío si no se sabe) y en «mensaje» el texto para el cliente.';
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return ReactivationWriter::schema();
    }

    /**
     * El mensaje sin IA según la causa, sin cifras.
     *
     * @param  array<string, mixed>  $facts
     */
    public static function fallback(array $facts): string
    {
        $name = is_string($facts['cliente'] ?? null) ? ' '.$facts['cliente'] : '';
        $order = is_array($facts['pedido_pendiente'] ?? null) ? (string) ($facts['pedido_pendiente']['numero'] ?? '') : '';
        $cause = array_search($facts['motivo'] ?? '', self::reasons(), true);

        return match ($cause) {
            'no_reply' => (string) __('Hola:name, perdona que no te hayamos respondido a tiempo. ¿Todavía te podemos ayudar con lo que preguntaste?', ['name' => $name]),
            'slow_reply' => (string) __('Hola:name, perdona la demora en responderte. ¿Todavía te podemos ayudar con lo que buscabas?', ['name' => $name]),
            'unpaid_order' => $order !== ''
                ? (string) __('Hola:name, vimos que tu pedido :order quedó pendiente de pago. ¿Te ayudamos a terminarlo?', ['name' => $name, 'order' => $order])
                : (string) __('Hola:name, vimos que tu pedido quedó pendiente de pago. ¿Te ayudamos a terminarlo?', ['name' => $name]),
            'cart_sent' => (string) __('Hola:name, ¿pudiste revisar lo que te preparamos? Si te queda alguna duda, te ayudo a terminar tu compra.', ['name' => $name]),
            'complaint' => (string) __('Hola:name, queremos saber si quedó resuelto lo que nos contaste. ¿Te podemos ayudar en algo más?', ['name' => $name]),
            default => (string) __('Hola:name, ¿pudiste decidirte? Si te queda alguna duda, aquí estamos para ayudarte.', ['name' => $name]),
        };
    }

    /** El largo del modo y, al final, el enlace de pago (en una línea si es la variable de una plantilla). */
    private static function finish(string $text, ?string $payUrl, string $mode): string
    {
        $max = $mode === 'template' ? ReactivationWriter::TEMPLATE_MAX : ReactivationWriter::MAX_CHARS;
        if ($mode === 'template') {
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        }
        $room = $payUrl !== null ? $max - mb_strlen($payUrl) - 2 : $max;
        if (mb_strlen($text) > $room) {
            $text = rtrim(mb_substr($text, 0, max(1, $room - 1))).'…';
        }
        if ($payUrl === null) {
            return $text;
        }

        return $mode === 'template' ? $text.' '.$payUrl : $text."\n\n".$payUrl;
    }
}
