<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Models\FlowRun;
use App\Domain\SalesQuotes\Models\SalesQuote;

/**
 * De qué es un recorrido (0.84.0): la cita, el pedido, el envío, la suscripción, el caso o la cotización por la que empezó.
 *
 * «Una persona nunca va dos veces a la vez por la misma automatización» también dejaba sin mensaje a lo que era distinto: la
 * segunda cita, el segundo pedido contraentrega, la segunda guía. Con uno de esos disparadores la regla es por la cosa y no
 * por la persona: cada una tiene su recorrido, y lo que pase con una no cierra el de la otra (`FlowSignals`). Con los demás
 * disparadores (visitas, leads, grupos, fechas) `of()` devuelve null y sigue siendo uno por persona.
 */
final readonly class RunSubject
{
    /** Dónde trae el evento el número de cada cosa. El de un pedido es de su tienda: dos tiendas pueden repetirlo. */
    private const IDS = [
        'appointment' => ['appointment_id'],
        'shipment' => ['shipment_id'],
        'subscription' => ['subscription_id'],
        'order' => ['order.order_id', 'order_id'],
        // Dos reclamos de la misma persona son dos cosas (0.91.0).
        'case' => ['case_id'],
        // Dos cotizaciones del chat son dos cosas (0.92.0). La del cotizador y la de una etapa siguen siendo de la persona (`named`).
        'quote' => ['quote_id'],
    ];

    /**
     * Lo mismo para lo que empieza «Cuando algo no pasa» (0.93.0): cada chat, cada lead y cada cobro tiene su recorrido. Los eventos de un
     * lead siguen siendo de la persona, como siempre: por eso van aparte y no en `IDS`.
     */
    private const WATCHED = ['chat' => ['conversation_id'], 'lead' => ['lead_id'], 'payment_link' => ['payment_link_id'], 'quote' => ['quote_id']];

    /** Con estos avisos la cosa ya terminó: lo que venga después de ese tipo es de otra (volvió a agendar, volvió a comprar). */
    private const ENDED = ['appointment.completed', 'appointment.no_show', 'appointment.cancelled', 'order.completed', 'order.cancelled', 'order.refunded', 'case.resolved',
        'quote.accepted', 'quote.declined'];

    /** Avisos de una cosa nueva: puede ser lo que el recorrido esperaba («que vuelva a comprar») aunque no sea la suya. */
    private const FRESH = ['appointment.booked', 'order.created', 'order.paid', 'order.completed', 'subscription.created', 'case.opened', 'quote.sent'];

    private function __construct(public string $type, public string $id, public ?string $site) {}

    /**
     * La cosa del disparador, o null si ese evento es de la persona.
     *
     * @param  array<mixed>  $props
     */
    public static function of(string $event, array $props, ?string $site = null): ?self
    {
        $type = explode('.', $event)[0];

        return self::about($event) ? self::named($type, $props, $site) : null;
    }

    /** ¿Ese evento es de una cosa? Entonces cada una tiene su recorrido. */
    public static function about(string $event): bool
    {
        return isset(self::IDS[explode('.', $event)[0]]);
    }

    public static function ofRun(FlowRun $run): ?self
    {
        return self::ofContext((array) ($run->context ?? []));
    }

    /**
     * Lo mismo con lo que va a llevar un recorrido que todavía no empieza (0.93.0).
     *
     * @param  array<string, mixed>  $context
     */
    public static function ofContext(array $context): ?self
    {
        $props = (array) ($context['props'] ?? []);
        $site = is_string($context['site_id'] ?? null) && $context['site_id'] !== '' ? $context['site_id'] : null;
        $watched = $context['watch']['subject'] ?? null;

        return is_string($watched) ? self::named($watched, $props, $site) : self::of((string) ($context['trigger'] ?? ''), $props, $site);
    }

    public function key(): string
    {
        return $this->type.':'.($this->site ?? '').':'.$this->id;
    }

    public function is(?self $other): bool
    {
        return $other !== null && $other->type === $this->type && $other->id === $this->id
            // Los recorridos de antes de la 0.84.0 no guardan la tienda.
            && ($this->site === null || $other->site === null || $this->site === $other->site);
    }

    /** ¿Dos recorridos de una misma automatización no pueden ir a la vez? Solo pueden si cada uno es de una cosa distinta. */
    public static function clash(?self $a, ?self $b): bool
    {
        return $a === null || $b === null || $a->is($b);
    }

    /**
     * ¿El evento es de esta misma cosa?
     *
     * @param  array<mixed>  $props
     */
    public function isIn(array $props, ?string $site): bool
    {
        return $this->is(self::named($this->type, $props, $site));
    }

    /**
     * ¿El evento le cambió algo a otra cosa del mismo tipo? Se confirmó otra cita o se canceló otro pedido: no es de este recorrido.
     *
     * @param  array<mixed>  $props
     */
    public static function belongsToAnother(FlowRun $run, string $event, array $props, ?string $site): bool
    {
        $own = self::ofRun($run);
        $theirs = $own !== null ? self::named($own->type, $props, $site) : null;

        return $own !== null && $theirs !== null && ! $own->is($theirs) && ! in_array($event, self::FRESH, true)
            && ! in_array(($run->context ?? [])['trigger'] ?? null, self::ENDED, true);
    }

    /** @param array<mixed> $props */
    private static function named(string $type, array $props, ?string $site): ?self
    {
        foreach (self::IDS[$type] ?? self::WATCHED[$type] ?? [] as $path) {
            $id = data_get($props, $path);
            if (is_scalar($id) && (string) $id !== '' && ($type !== 'quote' || str_starts_with((string) $id, SalesQuote::ID_PREFIX.'_'))) {
                return new self($type, (string) $id, $type === 'order' ? $site : null);
            }
        }

        return null;
    }
}
