<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Queries;

use App\Domain\Home\Actions\DismissTodayItem;
use App\Domain\Home\Queries\HomeOverview;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyPotential;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Las estrategias que más ayudan en una sección (0.20.0, investigación de competencia #13; docs/diseno/enfoque-v3.md
 * §2.2): una o dos tarjetas en la página de entrada de Conversaciones y de Clientes, con lo que hay en juego y «Activar».
 *
 * Cada sección tiene puestos (`SLOTS`) y cada puesto una lista de estrategias en orden: sale la primera que le sirve al
 * negocio (`serves`), se puede prender (`available` o `needs_setup`; ni activas, ni en pausa, ni fuera del plan, ni
 * «Próximamente»), no está ya en «Para hoy» de la persona (la misma lista del Inicio, `HomeOverview::todayStrategies`)
 * y la persona no descartó. Así una tienda ve cobrar los pagos pendientes en Conversaciones y un negocio de servicios,
 * responder y hacer seguimiento a cada contacto.
 *
 * «Ahora no» es por persona y dura 30 días, como «No me sirve» en «Para hoy»: se guarda en la misma tabla
 * (`home_dismissals`, DismissTodayItem) con la clave `section:<sección>:<estrategia>`. Lo que uno descarta no cambia lo
 * que ven los demás.
 */
final class SectionStrategies
{
    public const SECTIONS = ['conversations', 'customers'];

    /**
     * Los puestos de cada sección, cada uno con sus estrategias de la primera a la última. Conversaciones: el
     * seguimiento a quien no respondió y cobrar lo pendiente. Clientes: la recompra y traer de vuelta a quien se va.
     */
    public const SLOTS = [
        'conversations' => [
            'follow_up' => ['service_lead', 'quote_followup', 'ai_reactivate'],
            'collect' => ['payment_pending', 'abandoned_checkout'],
        ],
        'customers' => [
            'buy_again' => ['replenishment', 'second_purchase', 'periodic_service', 'services_reactivation'],
            'win_back' => ['winback', 'services_reactivation', 'lost_lead_revival'],
        ],
    ];

    /** Los estados con los que se sugiere: lista para prender o con algo que resolver antes. */
    private const SUGGESTIBLE = ['available', 'needs_setup'];

    public function __construct(
        private readonly StrategyCatalog $catalog,
        private readonly StrategyPotential $potential,
        private readonly HomeOverview $home,
    ) {}

    public static function dismissKey(string $section, string $strategy): string
    {
        return 'section:'.$section.':'.$strategy;
    }

    /**
     * @return array{section: string, currency: string, data: list<array<string, mixed>>}
     */
    public function handle(Workspace $workspace, ?User $user, string $section): array
    {
        $ctx = StrategyContext::for($workspace);
        $exclude = array_fill_keys($this->home->todayStrategies($workspace, $user), true);
        $dismissed = DismissTodayItem::active($workspace, $user !== null ? (string) $user->getKey() : null);
        $potentials = $this->potential->forWorkspace($workspace);
        $results = $this->catalog->results($ctx)['strategies'];
        $data = [];
        foreach (self::SLOTS[$section] ?? [] as $slot => $keys) {
            foreach ($keys as $key) {
                $definition = StrategyRegistry::find($key);
                if ($definition === null || isset($exclude[$key]) || isset($dismissed[self::dismissKey($section, $key)]) || ! $ctx->serves($definition)
                    || ! in_array($this->catalog->evaluate($definition, $ctx)['status'], self::SUGGESTIBLE, true)) {
                    continue;
                }
                $exclude[$key] = true;
                $data[] = ['slot' => $slot] + $this->catalog->present($definition, $ctx, $potentials, $results);
                break;
            }
        }

        return ['section' => $section, 'currency' => (string) ($workspace->currency ?: 'COP'), 'data' => $data];
    }
}
