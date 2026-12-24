<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions\Rules;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Suggestions\FlowCase;
use App\Domain\Flows\Suggestions\GraphEdit;
use App\Domain\Flows\Suggestions\LibraryMessages;
use App\Domain\Flows\Suggestions\NewMessages;
use App\Domain\Flows\Suggestions\Proposal;
use App\Domain\Flows\Support\TriggerData;

/**
 * Un solo intento: un carrito, un pago pendiente o una cotización con un solo mensaje. Agrega el segundo un día después, para quien todavía no
 * compra, no paga o no responde, y sin descuento: regalar algo lo decide el negocio. Si ya manda correos, el segundo va por correo (no cuesta);
 * si solo manda WhatsApp, por WhatsApp. Quien responde por WhatsApp no recibe el segundo: ya está hablando con el negocio.
 *
 * @phpstan-import-type NewMessage from NewMessages
 */
final class SingleTry implements SuggestionRule
{
    private const KINDS = ['cart.abandoned' => 'cart', 'checkout.started' => 'cart', 'order.payment_pending' => 'payment', 'quote.sent' => 'quote'];

    /** Con qué metas se sabe que no compraron, no pagaron o no se decidieron. Sin una, lo dicen sus pedidos. */
    private const KNOWN = ['cart' => [null, 'order.created', 'order.paid', 'order.completed'], 'payment' => [null, 'order.paid', 'order.completed'], 'quote' => ['lead.won']];

    private const DAY = ['value' => 1, 'unit' => 'days'];

    public function key(): string
    {
        return 'single_try';
    }

    public function propose(FlowCase $case): ?Proposal
    {
        $kind = self::KINDS[$case->event()] ?? null;
        $turns = $case->path?->turns() ?? [];
        if ($kind === null || count($turns) !== 1 || $case->has(NodeTypes::AB_SPLIT)) {
            return null;
        }
        $email = $whatsapp = null;
        foreach ($turns[0] as $node) {
            // Con otros canales, o con un texto distinto para cada caso, el segundo no se puede escribir igual para todos.
            if ($node['type'] === NodeTypes::SEND_EMAIL && $email === null) {
                $email = $node;
            } elseif ($node['type'] === NodeTypes::SEND_WHATSAPP && $whatsapp === null) {
                $whatsapp = $node;
            } else {
                return null;
            }
        }
        $like = $email ?? $whatsapp;
        if ($like === null) {
            return null;
        }
        $ends = $this->ends($case, $turns[0]);
        $message = $email !== null ? self::email($case, $email, $kind) : self::whatsapp($case, $like, $kind);
        $received = $ends === null || $message === null ? null : $case->received($turns[0]);
        if ($received === null || $received['missed'] < FlowCase::MIN_PEOPLE) {
            return null;
        }

        $edit = new GraphEdit($case->graph);
        if ($whatsapp !== null || $kind === 'quote') {
            $wait = $edit->after($ends, NodeTypes::WAIT_EVENT, ['event' => 'whatsapp.inbound', 'timeout' => self::DAY, 'filters' => []], 'w', 'timeout');
            $edit->finish($wait, 'event');
            $from = [$wait, 'timeout'];
        } else {
            $from = [$edit->after($ends, NodeTypes::WAIT, ['mode' => 'duration', 'duration' => self::DAY], 'w'), null];
        }
        $open = $kind === 'quote' ? $edit->after([$from], NodeTypes::CONDITION, self::openLead(), 'c', 'yes') : null;
        $edit->after([$open !== null ? [$open, 'yes'] : $from], $like['type'], $message['config'] + array_intersect_key($like['config'], ['kind' => 1, 'reclassify_reason' => 1, 'channel_account_id' => 1]), $email !== null ? 'em' : 'wa');

        return new Proposal($this->key(), $case, $edit, ['kind' => $kind, 'people' => $received['people'], 'missed' => $received['missed'], 'channel' => $email !== null ? 'email' : 'whatsapp', 'known' => in_array($case->flow->goalEvent(), self::KNOWN[$kind], true)],
            $received['missed'], 0.7, $message['templates'], $email !== null ? null : $received['countries']);
    }

    /**
     * El final de cada camino después del mensaje; null si más adelante algo espera o pregunta: ahí el negocio ya decidió qué sigue.
     *
     * @param  list<array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}>  $messages
     * @return list<array{0: string, 1: null}>|null
     */
    private function ends(FlowCase $case, array $messages): ?array
    {
        $ends = [];
        foreach ($messages as $message) {
            [$end, $wait] = $case->waitAfter($message['id']);
            if ($end === null || $wait !== null) {
                return null;
            }
            $ends[$end] = [$end, null];
        }

        return array_values($ends);
    }

    /**
     * @param  array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}  $first
     * @return array{config: array<string, mixed>, templates: list<NewMessage>}|null
     */
    private static function email(FlowCase $case, array $first, string $kind): ?array
    {
        $used = $case->template($first)?->library_key;
        if ($kind !== 'cart') {
            $key = $kind === 'payment' ? 'payment_pending_2' : 'quote_followup_2';

            return $used === $key ? null : self::library($case, $first, $key);
        }
        // Quien llegó al pago recibe primero «te faltó un paso»: el del carrito guardado sirve de segundo tal como está.
        if ($case->event() === 'checkout.started' && $used !== 'abandoned_cart_1') {
            return self::library($case, $first, 'abandoned_cart_1');
        }

        return ['config' => ['template_id' => NewMessages::ref(1)], 'templates' => [NewMessages::rewrite(1, 'abandoned_cart_1', __('Carrito abandonado · segundo recordatorio'), [
            'subject' => __("{{ contacto.nombre | default: 'Hola' }}, tu carrito sigue guardado"),
            'preheader' => __('Si tienes una duda con el envío o el pago, te ayudamos.'),
            'headline' => __('Tu carrito sigue guardado'),
            'intro' => __('Ayer dejaste tu compra a medias y guardamos lo que elegiste. Si tienes una duda con el envío o el pago, escríbenos y te ayudamos.'),
            'cta' => __('Volver a mi carrito'),
        ])]];
    }

    /**
     * @param  array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}  $first
     * @return array{config: array<string, mixed>, templates: list<NewMessage>}|null
     */
    private static function whatsapp(FlowCase $case, array $first, string $kind): ?array
    {
        $used = $case->template($first)?->library_key;
        $key = match ($kind) {
            'payment' => 'wa_payment_pending_2',
            'quote' => 'wa_quote_followup_last',
            default => $used === 'wa_abandoned_checkout' ? 'wa_abandoned_cart_1' : 'wa_abandoned_checkout',
        };

        return (! $case->whatsapp && FlowCase::isMarketing($first)) || $used === $key ? null : self::library($case, $first, $key);
    }

    /**
     * @param  array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}  $first
     * @return array{config: array<string, mixed>, templates: list<NewMessage>}|null
     */
    private static function library(FlowCase $case, array $first, string $key): ?array
    {
        $number = $first['type'] === NodeTypes::SEND_WHATSAPP ? $first['config']['channel_account_id'] ?? null : null;

        return LibraryMessages::state($case->workspace, $key, is_string($number) && $number !== '' ? $number : null) === LibraryMessages::BLOCKED
            || TriggerData::missing(LibraryMessages::needs($key), (array) $case->flow->trigger, $case->graph, $first['id']) !== [] ? null : ['config' => ['template_key' => $key], 'templates' => []];
    }

    /**
     * «Sigue abierta la cotización», tal como la pregunta la automatización de la biblioteca.
     *
     * @return array<string, mixed>
     */
    private static function openLead(): array
    {
        foreach ((array) (FlowLibrary::find('quote_followup')['graph']['nodes'] ?? []) as $node) {
            if ($node['type'] === NodeTypes::CONDITION) {
                return (array) $node['config'];
            }
        }

        return [];
    }
}
