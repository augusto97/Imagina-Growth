<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Orders;

use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Commerce\Shipping\ShipmentStatus;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Una novedad de un pedido que la persona espera (0.87.0, docs/diseno/agente-pregunta-equipo.md §3): qué pasó y cómo se dice, a ella y
 * al equipo. Todo sale de la tienda: la IA solo lo redacta, y si la IA no está, se manda `text()` tal cual.
 */
final class OrderNews
{
    /** Ya tiene guía y todavía no sale. */
    public const GUIDE = 'guide';

    public const SHIPPED = 'shipped';

    public const PAID = 'paid';

    /** Pasó a otro estado de la tienda, con su nombre. */
    public const STATUS = 'status';

    public const RETURNED = 'returned';

    public const SHIPPING_CANCELED = 'shipping_canceled';

    /** Ya no está en la tienda: eso no lo cuenta la IA, lo revisa una persona. */
    public const GONE = 'gone';

    /** De qué se habla: sin esto, «ya salió» puede ser cualquier cosa. */
    private const ABOUT = '/\b(?:pedidos?|paquetes?|compras?|orden|envios?|entrega|domicilio|pagos?|transferencia|abono|consignacion)\b/';

    /** Cómo se dice que algo ya pasó, sin tildes y en minúsculas. «Los pedidos son despachados el mismo día» no lo dice. */
    private const DONE = '(?:fue|fueron|ha sido|han sido|esta|estan|quedo|quedaron|aparece|aparecen|ya)\s+(?:ya\s+|como\s+)?';

    private const SENT = '(?:ya\s+)?(?:salio|salieron)|'.self::DONE.'(?:despachad|enviad)[oa]s?|ya\s+(?:te\s+)?(?:lo|la|los|las)\s+(?:despachamos|despacharon|enviamos|enviaron)|(?:va|van|esta|estan)\s+(?:ya\s+)?en camino';

    private const OUT = '(?:va|van|esta|estan|salio|salieron)\s+(?:ya\s+)?(?:en|a) reparto|lo (?:lleva|tiene) (?:el repartidor|la transportadora)';

    private const ARRIVED = self::DONE.'entregad[oa]s?|ya\s+(?:te\s+)?(?:lo|la|los|las)\s+(?:entregaron|entregamos|recibiste)|(?:ya\s+)?(?:te\s+)?(?:llego|llegaron)';

    private const MONEY = '(?:pago|transferencia|abono|consignacion)';

    /** Con esto antes, en la misma idea, no pasó: se niega, se espera o se promete. */
    private const NOT_YET = '/\b(?:no|todavia|aun|cuando|apenas|en cuanto|una vez|hasta que|antes de que|si|pronto|sera|seran|estara|falta)\b/';

    /**
     * @param  CarbonImmutable  $at  desde cuándo se sabe
     * @param  OrderCheck|null  $check  la promesa que cumple; null si la persona solo preguntó
     */
    public function __construct(
        public readonly string $kind,
        public readonly OrderState $order,
        public readonly CarbonImmutable $at,
        public readonly ?OrderCheck $check = null,
    ) {}

    /** Para la persona, sin la IA. */
    public function text(): string
    {
        $number = ['number' => $this->order->number];
        $detail = rtrim((string) $this->order->detail, '. ');
        $said = match ($this->kind) {
            self::GUIDE => __('Tu pedido :number ya tiene guía', $number).$this->guideAfter(),
            self::SHIPPED => ($this->order->shipment === 'in_transit' ? __('Tu pedido :number ya va en camino.', $number) : __('Tu pedido :number ya salió.', $number)).$this->guideLine(),
            'out_for_delivery' => __('Tu pedido :number ya está en reparto.', $number).$this->guideLine(),
            'delivered' => __('Tu pedido :number aparece como entregado.', $number),
            'exception' => $detail !== '' ? __('El envío de tu pedido :number tiene una novedad: :detail.', $number + ['detail' => $detail]) : __('El envío de tu pedido :number tiene una novedad.', $number),
            self::RETURNED => __('El envío de tu pedido :number aparece como devuelto.', $number),
            self::SHIPPING_CANCELED => __('El envío de tu pedido :number aparece como cancelado.', $number),
            self::PAID => __('Ya aparece el pago de tu pedido :number.', $number).($this->order->label !== '' ? ' '.__('Ahora está en «:label».', ['label' => $this->order->label]) : ''),
            'cancelled' => __('Tu pedido :number aparece cancelado.', $number),
            'refunded' => __('Tu pedido :number aparece reembolsado.', $number),
            'failed' => __('El pago de tu pedido :number no pasó.', $number),
            default => __('Tu pedido :number ahora está en «:label».', $number + ['label' => $this->order->label]),
        };
        $page = $this->order->page !== null && in_array($this->kind, [self::GUIDE, self::SHIPPED, 'out_for_delivery'], true) ? ' '.__('Síguelo aquí: :url', ['url' => $this->order->page]) : '';

        return $said.$page.($this->isBad() ? ' '.__('¿Quieres que lo revise una persona del equipo?') : '');
    }

    /**
     * Para el equipo, después de «el pedido 10683»: «ya salió (guía SV1 de Servientrega)».
     *
     * @param  bool  $guide  con la guía; sin ella, para el título de un aviso
     */
    public function brief(bool $guide = true): string
    {
        $detail = rtrim((string) $this->order->detail, '. ');
        $note = $guide ? $this->guideNote() : '';

        return match ($this->kind) {
            self::GUIDE => __('ya tiene guía').$note,
            self::SHIPPED => ($this->order->shipment === 'in_transit' ? __('ya va en camino') : __('ya salió')).$note,
            'out_for_delivery' => __('ya está en reparto').$note,
            'delivered' => __('aparece como entregado'),
            'exception' => $detail !== '' ? __('el envío tiene una novedad: :detail', ['detail' => $detail]) : __('el envío tiene una novedad'),
            self::RETURNED => __('el envío aparece como devuelto'),
            self::SHIPPING_CANCELED => __('el envío aparece como cancelado'),
            self::PAID => __('ya aparece el pago'),
            'cancelled' => __('aparece cancelado'),
            'refunded' => __('aparece reembolsado'),
            'failed' => __('el pago no pasó'),
            self::GONE => __('ya no aparece en la tienda'),
            default => __('ahora está en «:label»', ['label' => $this->order->label]),
        };
    }

    /** Lo que lee el agente: qué pasó y los datos que puede dar. */
    public function facts(): string
    {
        $parts = ['Pedido '.$this->order->number.': '.$this->brief().'.', $this->order->label !== '' ? 'Estado en la tienda: '.$this->order->label.'.' : null,
            $this->order->shipment !== null ? 'Envío: '.ShipmentStatus::words($this->order->shipment).'.' : null, $this->order->page !== null ? 'Enlace para seguirlo: '.$this->order->page : null];

        return (string) preg_replace('/[\x00-\x1F]+/u', ' ', implode(' ', array_filter($parts)));
    }

    /** ¿Es una mala noticia? Se ofrece que una persona la revise. */
    public function isBad(): bool
    {
        return in_array($this->kind, ['exception', self::RETURNED, self::SHIPPING_CANCELED, 'cancelled', 'failed'], true);
    }

    /**
     * ¿Este mensaje le cuenta esto? Con el número de guía, el enlace para seguirlo o las palabras de lo que pasó, si no lo niega, lo
     * espera o lo promete. En la duda, no: es peor que nadie se lo cuente.
     */
    public function saidIn(string $text): bool
    {
        if ($this->hasGuide($text)) {
            return true;
        }
        $about = $this->names($text) || preg_match(self::ABOUT, self::plain($text)) === 1;
        foreach (preg_split('/(?<=[.!?\n])\s*/u', $text) ?: [] as $sentence) {
            if (preg_match_all('/\b(?:'.$this->words().')\b/', $plain = self::plain($sentence), $m, PREG_OFFSET_CAPTURE) < 1 || str_ends_with($plain, '?')) {
                continue;
            }
            foreach ($m[0] as [$said, $offset]) {
                // Lo que va antes en la misma idea: «no te preocupes, ya salió» sí lo dice.
                $before = (string) preg_replace('/^.*[,.;:!]/s', '', substr($plain, 0, $offset));
                if (($about || str_starts_with($said, 'ya ')) && ($this->kind === 'failed' || preg_match(self::NOT_YET, $before.$said) !== 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** ¿Este mensaje habla de ese pedido? Pudo contárselo con otras palabras: lo decide el agente, que lee el mensaje. */
    public function mentionedIn(string $text): bool
    {
        return $this->names($text) || $this->hasGuide($text) || preg_match(self::ABOUT, self::plain($text)) === 1;
    }

    /** ¿Nombra este pedido por su número? */
    public function names(string $text): bool
    {
        return $this->order->named($text);
    }

    private function hasGuide(string $text): bool
    {
        $guide = OrderShipment::keyOf($this->order->guide);

        return ($guide !== null && mb_strlen($guide) >= 3 && str_contains((string) OrderShipment::keyOf($text), $guide)) || ($this->order->page !== null && str_contains($text, $this->order->page));
    }

    /** Sin tildes y en minúsculas. «Sí, ya salió» no es la condición «si ya salió». */
    private static function plain(string $text): string
    {
        return trim(Str::lower(Str::ascii((string) preg_replace('/(?<![\pL])[sS][íÍ](?![\pL])/u', '', $text))));
    }

    /** Lo de después ya incluye lo de antes: a quien le dijeron que lo entregaron no se le cuenta que salió. */
    private function words(): string
    {
        $label = self::plain($this->order->label);

        return match ($this->kind) {
            self::GUIDE, self::SHIPPED => self::SENT.'|'.self::OUT.'|'.self::ARRIVED,
            'out_for_delivery' => self::OUT.'|'.self::ARRIVED,
            'delivered' => self::ARRIVED,
            'exception' => '(?:hubo|hay|tiene|tuvo|presenta|presento)\s+(?:una?\s+|algun\s+|alguna\s+)?(?:novedad|problema|inconveniente|retraso|demora)',
            self::RETURNED => self::DONE.'(?:devuelt[oa]s?|de vuelta)|(?:lo\s+)?devolvieron',
            self::PAID => self::MONEY.'\s+(?:ya\s+)?(?:(?:fue|ha sido|esta|quedo|aparece)\s+(?:ya\s+|como\s+)?(?:confirmad|recibid|aprobad|registrad)[oa]|llego|entro|aparece)'
                .'|(?:recibimos|confirmamos|aprobamos|registramos|llego|entro|aparece)\s+(?:ya\s+)?(?:tu|el|su|la)\s+'.self::MONEY.'|'.self::DONE.'pagad[oa]',
            'cancelled', self::SHIPPING_CANCELED => self::DONE.'cancelad[oa]s?|(?:lo|se)\s+(?:cancelamos|cancelaron|cancelo)|cancelamos (?:tu|el) (?:pedido|envio)',
            'refunded' => self::DONE.'reembolsad[oa]s?|(?:te\s+)?(?:lo\s+)?reembolsamos|devolvimos (?:tu|el|la) (?:dinero|plata|pago)',
            'failed' => 'no paso|(?:lo\s+)?rechazo|(?:fue\s+)?rechazad[oa]|fallo|fallid[oa]|no se pudo cobrar',
            default => $label !== '' ? preg_quote($label, '/') : '(?!)',
        };
    }

    /** « Va con Servientrega, guía SV1.» */
    private function guideLine(): string
    {
        [$carrier, $guide] = [$this->order->carrier, $this->order->guide];

        return match (true) {
            $carrier !== null && $guide !== null => ' '.__('Va con :carrier, guía :guide.', ['carrier' => $carrier, 'guide' => $guide]),
            $guide !== null => ' '.__('Guía: :guide.', ['guide' => $guide]),
            default => '',
        };
    }

    /** «Tu pedido ya tiene guía: SV1 de Servientrega.» */
    private function guideAfter(): string
    {
        [$carrier, $guide] = [$this->order->carrier, $this->order->guide];

        return match (true) {
            $carrier !== null && $guide !== null => ': '.__(':guide de :carrier', ['guide' => $guide, 'carrier' => $carrier]).'.',
            $guide !== null => ': '.$guide.'.',
            default => '.',
        };
    }

    private function guideNote(): string
    {
        [$carrier, $guide] = [$this->order->carrier, $this->order->guide];

        return match (true) {
            $carrier !== null && $guide !== null => ' ('.__('guía :guide de :carrier', ['guide' => $guide, 'carrier' => $carrier]).')',
            $guide !== null => ' ('.__('guía :guide', ['guide' => $guide]).')',
            default => '',
        };
    }
}
