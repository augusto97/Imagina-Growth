<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Sources;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Brief\FindsBriefPoint;
use App\Domain\Home\Queries\HomeMoney;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Las estrategias (0.89.0): las prendidas que tienen un problema, una sola vez por problema aunque afecte a varias, y la que más podría
 * traer de las que faltan por prender, solo mientras el dinero generado esté en cero o bajo (antes era la tarjeta «Te conviene prender»).
 */
final class StrategySource implements BriefSource, FindsBriefPoint
{
    private const ACTIVATE = 'activate_strategy';

    /** Problemas que ya dice un aviso rojo de arriba del Inicio, con la clave de ese aviso (`HomeConversations::alerts`). */
    private const ABOVE = ['template_rejected' => 'templates_rejected'];

    public function __construct(private readonly StrategyCatalog $catalog, private readonly HomeMoney $money) {}

    public function group(): string
    {
        return 'strategy';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        $known = $context->strategies;
        $broken = [];
        foreach (StrategyRegistry::all() as $definition) {
            $eval = $this->catalog->evaluate($definition, $known);
            $problem = $eval['status'] === 'attention' ? ($eval['state']->problems[0] ?? 'channel_down') : null;
            // Lo de la IA lo dice el aviso rojo de arriba; lo de la web sin conectar, su propio punto.
            if ($problem !== null && $problem !== 'ai_unavailable' && ! ($problem === 'site_down' && ! $known->hasSite())) {
                $broken[$problem][] = $definition->key;
            }
        }
        $points = [];
        foreach ($broken as $problem => $strategies) {
            $cause = $problem === 'channel_down' && $known->channelDown('whatsapp') && ! $known->channelDown('email') ? 'whatsapp_down' : (self::ABOVE[$problem] ?? null);
            $points[] = OwnPoint::make('strategy_attention', $this->group(), BriefPoint::LOSING,
                ['kind' => 'link', 'to' => count($strategies) === 1 ? 'estrategias/'.$strategies[0] : 'estrategias', 'payload' => array_filter(['strategies' => $strategies, 'cause' => $cause])],
                count($strategies), ['name' => $this->catalog->texts($strategies[0], $known)['name']], 'strategy_attention:'.$problem, __('strategies.problems.'.$problem), dismissible: false);
        }
        if ($known->hasSite() && $this->money->low($workspace, $known) && ($top = $this->money->topPotential($workspace, $known)) !== null) {
            $points[] = $this->activate($top);
        }

        return $points;
    }

    /** La de ayer sigue sirviendo aunque hoy otra traiga más: se abre desde su aviso mientras no se prenda. */
    public function find(Workspace $workspace, BriefContext $context, string $key): ?BriefPoint
    {
        $definition = str_starts_with($key, self::ACTIVATE.':') ? StrategyRegistry::find(substr($key, strlen(self::ACTIVATE) + 1)) : null;
        $potential = $definition !== null && $context->strategies->hasSite() ? $this->money->potentialOf($workspace, $context->strategies, $definition) : null;

        return $potential === null ? null : $this->activate($potential);
    }

    /** @param array<string, mixed> $potential `HomeMoney::potentialOf` */
    private function activate(array $potential): BriefPoint
    {
        $key = (string) $potential['strategy'];

        return OwnPoint::make(self::ACTIVATE, $this->group(), BriefPoint::GAIN, ['kind' => 'flow', 'to' => 'estrategias/'.$key, 'payload' => ['strategy' => $key]],
            params: ['name' => (string) $potential['name']], key: self::ACTIVATE.':'.$key, why: (string) $potential['summary'],
            money: (float) ($potential['estimated'] ?? 0) > 0 ? (float) $potential['estimated'] : null, ability: 'manageMarketing');
    }
}
