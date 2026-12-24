<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Sources;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Payments\Queries\ChargeList;
use App\Domain\Services\Leads\Assistant\TodayList;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * El dinero que se está perdiendo ahora (0.89.0): pagos por revisar, cobros sin pagar y posibles clientes sin atender. Cada cifra es la de la
 * pantalla que abre. Los chats que esperan ya se ven arriba, en su tarjeta: solo salen aquí si esa tarjeta no está (un canal que se
 * desconectó hace tiempo); en el resumen de la mañana los dice la línea de ayer.
 */
final class MoneySource implements BriefSource
{
    public function __construct(private readonly HomeConversations $conversations, private readonly ChargeList $charges, private readonly TodayList $leads) {}

    public function group(): string
    {
        return 'money';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        return array_values(array_filter([...$this->payments($workspace, $context), $this->contacts($workspace, $context), $this->chats($workspace, $context)]));
    }

    /** @return list<BriefPoint> */
    private function payments(Workspace $workspace, BriefContext $context): array
    {
        if (! $context->role->can('useInbox')) {
            return [];
        }
        $todo = $this->charges->todo($workspace, (string) $context->userId, $context->role->can('viewAllContacts'));
        $points = [];
        if ($todo['review']['count'] > 0) {
            $points[] = OwnPoint::make('payments_review', $this->group(), BriefPoint::LOSING, ['kind' => 'link', 'to' => 'cobros?estado=review'], $todo['review']['count'],
                money: self::inOwnCurrency($workspace, $todo['review']['amounts']), dismissible: false);
        }
        // Un cobro de esta mañana todavía no es un problema: sale cuando alguno lleva más de un día. La cifra es la de la pantalla (todos los pendientes).
        if ($todo['pending']['count'] > 0 && $todo['pending']['oldest']?->lessThan($context->now->subDay()) === true) {
            $money = self::inOwnCurrency($workspace, $todo['pending']['amounts']);
            $points[] = OwnPoint::make('payments_unpaid', $this->group(), BriefPoint::LOSING, ['kind' => 'link', 'to' => 'cobros?estado=pending'], $todo['pending']['count'],
                ['amount' => implode(' + ', array_map(fn (array $a) => Money::format($a['amount'], $a['currency']).(count($todo['pending']['amounts']) > 1 ? ' '.$a['currency'] : ''), $todo['pending']['amounts']))],
                money: $money);
        }

        return $points;
    }

    /** Los posibles clientes que tocan hoy (la lista «Hoy» del vendedor). */
    private function contacts(Workspace $workspace, BriefContext $context): ?BriefPoint
    {
        if (! $context->strategies->module('services') || ! $context->role->can('useLeads')
            || ! DB::table('leads')->where('workspace_id', $workspace->id)->whereNull('won_at')->whereNull('lost_at')->exists()) {
            return null;
        }
        $counts = $this->leads->counts($workspace, null, $context->now);
        $n = (int) ($counts['reply'] ?? 0) + (int) ($counts['first_contact'] ?? 0) + (int) ($counts['task'] ?? 0) + (int) ($counts['next_step'] ?? 0);

        // En una tienda, `/hoy` a secas lleva a «Hoy en tu tienda» (0.81.0): estos son los del embudo.
        return $n === 0 ? null : OwnPoint::make('contact_leads', $this->group(), BriefPoint::LOSING,
            ['kind' => 'link', 'to' => $context->strategies->businessType() === 'store' ? 'hoy?ver=embudo' : 'hoy'], $n, dismissible: false);
    }

    private function chats(Workspace $workspace, BriefContext $context): ?BriefPoint
    {
        if (! $context->strategies->module('inbox') || ! $context->role->can('useInbox') || $this->conversations->live($workspace, $context->strategies)) {
            return null;
        }
        $n = HomeConversations::waitingQuery($workspace->id)->count();

        return $n === 0 ? null : OwnPoint::make('reply_conversations', $this->group(), BriefPoint::LOSING, ['kind' => 'link', 'to' => 'bandeja'], $n, dismissible: false);
    }

    /**
     * Lo que suman, si todo está en la moneda del negocio: pesos y dólares no se suman.
     *
     * @param  list<array{currency: string, amount: string}>  $amounts
     */
    private static function inOwnCurrency(Workspace $workspace, array $amounts): ?float
    {
        return count($amounts) === 1 && $amounts[0]['currency'] === (string) ($workspace->currency ?: 'COP') ? (float) $amounts[0]['amount'] : null;
    }
}
