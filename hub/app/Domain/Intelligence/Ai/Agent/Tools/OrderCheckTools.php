<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderNews;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Data\AiTool;
use Carbon\CarbonImmutable;

/**
 * `check_later(order_number, waiting_for)` (0.87.0, docs/diseno/agente-pregunta-equipo.md §3): el agente queda de avisarle a la persona
 * cuando su pedido salga, se pague o cambie. Aquí solo queda la promesa en `AgentRun::$orderPromises`; se guarda con la respuesta del
 * turno (`OrderChecks::schedule`) y la cumple `igr:agent:order-checks`.
 *
 * Solo después de consultar el pedido con `get_order_status`, que comprueba que es de esa persona. Va con la habilidad «Pedidos».
 */
final class OrderCheckTools
{
    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        if (! $run->checksOrders) {
            return [];
        }

        return [new AiTool(OrderChecks::TOOL,
            'Quedas de avisarle a la persona cuando su pedido cambie: tú misma le escribes por este chat apenas haya novedad. Úsala después de get_order_status, si lo que espera todavía no ha pasado. '
            .'Solo para pedidos de la tienda; una cita, una transferencia o un cobro ya avisan solos.',
            ['type' => 'object', 'properties' => (object) [
                'order_number' => ['type' => 'string', 'description' => 'El número del pedido que acabas de consultar, p. ej. 10683'],
                'waiting_for' => ['type' => 'string', 'enum' => OrderCheck::WAITING_FOR, 'description' => 'Qué espera la persona: shipment = que salga o que llegue; payment = que entre el pago; status = cualquier cambio'],
            ], 'required' => ['order_number', 'waiting_for'], 'additionalProperties' => false],
            fn (array $in): array => self::check($run, $in))];
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private static function check(AgentRun $run, array $in): array
    {
        $number = (string) preg_replace('/[^0-9A-Za-z\-]/', '', (string) ($in['order_number'] ?? ''));
        $waiting = in_array($in['waiting_for'] ?? null, OrderCheck::WAITING_FOR, true) ? $in['waiting_for'] : 'status';
        $order = OrderChecks::seen($run, $number);
        if ($order === null) {
            return ['scheduled' => false, 'note' => 'Primero consulta ese pedido con get_order_status. Si no lo encuentra, no quedes de avisar.'];
        }
        if ($run->news !== null) {
            return ['scheduled' => false, 'note' => 'Ahora solo cuéntale la novedad, sin quedar de avisarle otra vez.'];
        }
        $already = $order->already($waiting);
        if ($already !== null) {
            $run->orderNews[] = $news = new OrderNews($already, $order, CarbonImmutable::now());

            return ['scheduled' => false, 'note' => 'No hay nada que esperar: '.$news->facts().' Díselo, sin quedar de avisarle.'];
        }
        if (OrderChecks::withTheTeam($run, $number)) {
            return ['scheduled' => false, 'note' => 'De ese pedido ya quedó pendiente alguien del equipo: dile cómo va y que el equipo le escribe.'];
        }
        if ($run->handoffReason !== null) {
            return ['scheduled' => false, 'note' => 'La conversación ya pasa a una persona del equipo: ella sigue con ese pedido.'];
        }
        if (! OrderChecks::promised($run, $number) && OrderChecks::full($run)) {
            return ['scheduled' => false, 'note' => 'Ya quedaste de avisarle de otros pedidos. Dile cómo va este y que te lo pregunte cuando quiera.'];
        }
        OrderChecks::promise($run, $order, $waiting);

        return ['scheduled' => true, 'next' => 'Dile en una frase cómo va y que le escribes por aquí apenas haya novedad. No prometas un día ni una hora.'];
    }
}
