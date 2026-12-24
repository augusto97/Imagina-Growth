<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners\Own;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Support\AgentCharges;
use App\Domain\Intelligence\Ai\Agent\Support\AgentPaymentLink;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Models\PaymentAccount;
use App\Support\Money\Decimal;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Validation\ValidationException;

/**
 * Mandar un cobro (0.90.0): uno de la lista del negocio (`AgentCharges`), cuando lo confirma el cliente o lo autoriza el equipo. Quien lo
 * autoriza puede cambiar el concepto y el valor; la IA, nunca. El enlace queda a nombre de quien lo autorizó, y lo que una persona
 * autoriza no gasta los topes de la IA.
 */
final class ChargeRunner extends OwnRunner
{
    public function __construct(private readonly AgentPaymentLink $links) {}

    public function type(): string
    {
        return OwnThings::type(OwnThings::CHARGE);
    }

    /**
     * @param  array{concept: string, amount: string, kind: string}  $item
     * @return array<string, mixed>
     */
    public static function data(array $item, string $currency): array
    {
        return ['concept' => $item['concept'], 'amount' => $item['amount'], 'kind' => $item['kind'], 'currency' => $currency];
    }

    /** Con lo que cambió una persona: las mismas reglas de un cobro de la lista. */
    public function values(AgentAction $action, array $input): array
    {
        $concept = trim((string) preg_replace('/\s+/u', ' ', is_scalar($input['concept'] ?? null) ? (string) $input['concept'] : ''));
        if ($concept === '') {
            return [$input, ['field' => 'concept', 'message' => (string) __('Escribe qué se cobra.'), 'missing' => true]];
        }
        if (mb_strlen($concept) > AgentCharges::CONCEPT_MAX) {
            return [$input, ['field' => 'concept', 'message' => (string) __('Escríbelo más corto: máximo :max letras.', ['max' => AgentCharges::CONCEPT_MAX]), 'missing' => false]];
        }
        $amount = $input['amount'] ?? null;
        if (! is_numeric($amount) || (float) $amount <= 0 || (float) $amount > CreatePaymentLink::MAX_AMOUNT) {
            return [$input, ['field' => 'amount', 'message' => (string) __('Escribe un valor mayor que cero.'), 'missing' => false]];
        }

        return [['concept' => $concept, 'amount' => Decimal::of((string) $amount)] + $input, null];
    }

    public function system(AgentAction $action): string
    {
        return (string) __('tu cuenta de cobros');
    }

    public function summary(ActionCall $call): string
    {
        return (string) __('Te mando el enlace para pagar :what: :amount. ¿Confirmas?', ['what' => self::what($call), 'amount' => self::amount($call)]);
    }

    public function fields(ActionCall $call): array
    {
        return [
            self::field('concept', self::str($call, 'kind') === 'deposit' ? (string) __('Anticipo de') : (string) __('Qué se cobra'), self::str($call, 'concept'), 'string'),
            self::field('amount', (string) __('Valor'), self::amount($call), 'money', self::str($call, 'amount')) + ['currency' => self::str($call, 'currency')],
        ];
    }

    public function cannot(ActionCall $call): ?string
    {
        $account = PaymentAccount::preferred();

        return match (true) {
            $account === null => (string) __('No hay una cuenta activa para cobrar. Conéctala en Conexiones y vuelve a intentarlo.'),
            $account->currency !== self::str($call, 'currency') => (string) __('Tu cuenta ahora cobra en :now y este cobro está en :was. Dile que no y revisa la lista en Agente → Cómo atiende → Cobros.', ['now' => $account->currency, 'was' => self::str($call, 'currency')]),
            default => null,
        };
    }

    public function run(ActionCall $call): ActionOutcome
    {
        $started = hrtime(true);
        $ms = fn (): int => intdiv(hrtime(true) - $started, 1_000_000);
        [$contact, $account] = [$call->contact, PaymentAccount::preferred()];
        if (($why = $this->cannot($call)) !== null || $contact === null || $account === null) {
            return ActionOutcome::failed('refused', $ms(), why: $why);
        }
        $by = $call->runId !== null ? AgentActionRun::query()->whereKey($call->runId)->first()?->decided_by : null;
        [$kind, $concept, $amount] = [self::str($call, 'kind'), self::str($call, 'concept'), self::str($call, 'amount')];
        $rules = OwnThings::settingsOf(self::workspace()->id, $call->conversation)->chargeRules();
        try {
            $link = AgentPaymentLink::locked($contact->workspace_id, fn () => AgentPaymentLink::pending($contact, $account->id, $kind, $concept, $amount)
                ?? ($by === null && AgentPaymentLink::limited($contact, $rules) ? null : $this->links->create($contact, $call->conversation, $kind, $concept, $amount, $by)));
        } catch (LockTimeoutException) {
            return ActionOutcome::failed('busy', $ms(), why: (string) __('Hay otro cobro en curso. Inténtalo otra vez en un momento.'));
        } catch (ValidationException $e) {
            // La pasarela no lo creó y aquí no quedó nada: se puede intentar otra vez.
            report($e);

            return ActionOutcome::failed('refused', $ms(), why: (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage()));
        }
        if ($link === null) {
            return ActionOutcome::failed('refused', $ms(), why: (string) __('La IA ya mandó todos los cobros que puede hoy.'));
        }

        return new ActionOutcome(true, null, $ms(), [(string) __('Qué se cobra') => $concept, (string) __('Valor') => self::amount($call)],
            left: ['say' => (string) __('Aquí tienes el enlace para pagar :what: :amount.', ['what' => self::what($call), 'amount' => self::amount($call)]), 'link' => (string) $link->url, 'charge' => $link->id]);
    }

    /** «Consulta inicial» o «el anticipo de Plan mensual». */
    private static function what(ActionCall $call): string
    {
        return self::str($call, 'kind') === 'deposit' ? (string) __('el anticipo de :concept', ['concept' => self::str($call, 'concept')]) : self::str($call, 'concept');
    }

    private static function amount(ActionCall $call): string
    {
        return OrderActions::money(self::str($call, 'amount'), self::str($call, 'currency'));
    }
}
