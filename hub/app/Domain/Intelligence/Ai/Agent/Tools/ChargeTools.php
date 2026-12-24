<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Intelligence\Ai\Agent\Runners\Own\ChargeRunner;
use App\Domain\Intelligence\Ai\Agent\Support\AgentCharges;
use App\Domain\Intelligence\Ai\Agent\Support\AgentPaymentLink;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Payments\Exceptions\LinkNotCreated;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use Illuminate\Validation\ValidationException;

/**
 * El agente cobra (0.80.0, inteligencia.md §6.21): `send_charge` crea el enlace de Mercado Pago o Wompi de uno de los cobros
 * que cargó el negocio (`AgentCharges`). El modelo solo elige el nombre corto: el concepto, el valor y la moneda salen de la
 * lista. Solo si el negocio lo prendió, con una cuenta de cobros activa y cuando la IA atiende sola (`AgentRun::$organizing`):
 * en una sugerencia o un seguimiento no se crea nada. Un enlace igual que la persona no ha pagado se vuelve a mandar en vez
 * de crear otro. Queda en la auditoría (`payments.link_created` con `via: ai`) y la burbuja del chat dice si ya se pagó.
 *
 * Si el negocio pidió que lo confirme el cliente o lo autorice el equipo (0.90.0, `OwnThings::CHARGE`), aquí no se crea nada: se pide
 * por `ActionTools::own` y lo crea `Runners\Own\ChargeRunner`.
 */
final class ChargeTools
{
    public const NAME = 'send_charge';

    public const LIMITED = 'Se llegó al máximo de cobros que puede mandar la IA hoy. Pasa el chat al equipo para que lo cobre.';

    public function __construct(private readonly AgentPaymentLink $links, private readonly ActionTools $actions) {}

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        if (! $run->organizing || (! $run->isTest && ($run->conversation === null || $run->contact === null))) {
            return [];
        }
        $rules = $run->settings->chargeRules();
        $account = AgentCharges::account($rules);
        if ($account === null) {
            return [];
        }
        $byKey = array_column($rules['items'], null, 'key');
        $lines = self::lines($rules['items'], $account->currency);
        $mode = OwnThings::mode($run->settings, OwnThings::CHARGE);

        return [new AiTool(self::NAME,
            "Crea el enlace para que la persona pague en línea uno de estos cobros del negocio y te lo devuelve para que lo compartas:\n{$lines}\n"
                .'Úsala solo cuando la persona ya dijo que quiere pagar justo eso y ya sabe cuánto es. El valor es el de la lista: no lo cambies, no lo sumes, no lo partas ni ofrezcas otro. '
                .'Si lo que quiere pagar no está en la lista, pasa el chat al equipo. Nunca digas que ya pagó: el sistema le avisa cuando el pago entre.'.self::asks($mode),
            ['type' => 'object', 'properties' => (object) ['charge' => ['type' => 'string', 'enum' => array_keys($byKey), 'description' => 'El nombre corto del cobro, tal cual está en la lista']],
                'required' => ['charge'], 'additionalProperties' => false],
            function (array $in) use ($run, $byKey, $rules, $account, $mode): array {
                $item = $byKey[(string) ($in['charge'] ?? '')] ?? null;
                if ($item === null) {
                    return ['ok' => false, 'note' => 'Ese cobro no está en la lista. Pasa el chat al equipo si la persona quiere pagar otra cosa.'];
                }
                $about = ['concept' => $item['concept'], 'amount' => OrderActions::money($item['amount'], $account->currency)];
                if (($asked = $this->ask($run, $item, $rules, $account, $mode)) !== null) {
                    return $asked;
                }
                if ($run->isTest || $run->contact === null || $run->conversation === null) {
                    return ['ok' => true] + $about + ['note' => 'Es una prueba: no se crea el enlace. En un chat real iría aquí; responde como si lo compartieras, sin inventar una dirección.'];
                }
                // Dos mensajes seguidos de la persona no crean dos cobros ni se saltan el tope.
                $link = AgentPaymentLink::locked($run->workspace->id, fn () => $this->link($run, $item, $rules, $account->id));
                if (is_string($link)) {
                    return ['ok' => false, 'note' => $link];
                }
                $run->charge = $link;
                $run->requiredLink = (string) $link->url;

                return ['ok' => true] + $about + ['url' => (string) $link->url, 'expires_at' => $link->expires_at?->toIso8601String(), 'note' => 'Comparte el enlace tal cual con el concepto y el valor.'];
            })];
    }

    /** Los cobros de la lista como hechos del turno (`ReplyGuard`): decir cuánto es uno no es inventar un precio. */
    public static function facts(AgentRun $run): string
    {
        $rules = $run->settings->chargeRules();
        $account = $rules['enabled'] && $run->organizing ? AgentCharges::account($rules) : null;

        return $account !== null ? self::lines($rules['items'], $account->currency) : '';
    }

    /** @param list<array{key: string, concept: string, amount: string, kind: string, when: string|null}> $items */
    private static function lines(array $items, string $currency): string
    {
        return implode("\n", array_map(fn (array $i) => "- {$i['key']}: ".($i['kind'] === 'deposit' ? 'anticipo de ' : '')."{$i['concept']}, ".OrderActions::money($i['amount'], $currency)
            .($i['when'] !== null ? ". Cuándo: {$i['when']}" : ''), $items));
    }

    /**
     * El enlace pendiente que ya tenía por lo mismo, o uno nuevo; un texto si no se puede.
     *
     * @param  array{key: string, concept: string, amount: string, kind: string, when: string|null}  $item
     * @param  array{enabled: bool, currency: string|null, per_person: int, per_day: int, items: list<array<string, mixed>>}  $rules
     */
    private function link(AgentRun $run, array $item, array $rules, string $accountId): PaymentLink|string
    {
        $contact = $run->contact;
        if ($contact === null) {
            return 'No se puede cobrar en este chat.';
        }
        $pending = AgentPaymentLink::pending($contact, $accountId, $item['kind'], $item['concept'], $item['amount']);
        if ($pending !== null) {
            return $pending;
        }
        if (AgentPaymentLink::limited($contact, $rules)) {
            return self::LIMITED;
        }
        try {
            return $this->links->create($contact, $run->conversation, $item['kind'], $item['concept'], $item['amount']);
        } catch (LinkNotCreated|ValidationException $e) {
            report($e);

            return 'No se pudo crear el enlace. Dile a la persona que el equipo le ayuda con el pago y pasa el chat.';
        }
    }

    /**
     * Si antes lo confirma el cliente o lo autoriza el equipo (0.90.0), lo que recibe la IA: que lo pidió. Null si se manda de una vez: ese
     * es su permiso, o la persona ya tiene ese mismo enlace sin pagar y solo hay que repetírselo.
     *
     * @param  array{key: string, concept: string, amount: string, kind: string, when: string|null}  $item
     * @param  array{enabled: bool, currency: string|null, per_person: int, per_day: int, items: list<array<string, mixed>>}  $rules
     * @return array<string, mixed>|null
     */
    private function ask(AgentRun $run, array $item, array $rules, PaymentAccount $account, string $mode): ?array
    {
        if ($mode === 'alone') {
            return null;
        }
        if (! $run->isTest && $run->contact !== null) {
            if (AgentPaymentLink::pending($run->contact, $account->id, $item['kind'], $item['concept'], $item['amount']) !== null) {
                return null;
            }
            // Los topes son de lo que la IA cobra sin que una persona lo autorice.
            if ($mode === 'customer' && AgentPaymentLink::limited($run->contact, $rules)) {
                return ['ok' => false, 'note' => self::LIMITED];
            }
        }

        return $this->actions->own($run, OwnThings::action(OwnThings::CHARGE, $mode), ChargeRunner::data($item, $account->currency));
    }

    /** Qué hace falta antes de mandarlo, para la IA; con «La usa sola», nada: es la descripción de siempre. */
    public static function asks(string $mode): string
    {
        return match ($mode) {
            'customer' => ' Antes de mandarlo, la persona lo confirma con un botón.',
            'team' => ' Lo autoriza una persona del equipo antes de mandarse: no prometas el enlace todavía.',
            default => '',
        };
    }
}
