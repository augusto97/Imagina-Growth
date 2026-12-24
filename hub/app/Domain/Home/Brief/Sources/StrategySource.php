<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Sources;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Queries\HomeMoney;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Las estrategias (0.89.0): las prendidas que tienen un problema, una sola vez por problema aunque afecte a varias, y la que más podría
 * traer de las que faltan por prender, solo mientras el dinero generado esté en cero o bajo (antes era la tarjeta «Te conviene prender»).
 */
final class StrategySource implements BriefSource
{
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
            $points[] = OwnPoint::make('activate_strategy', $this->group(), BriefPoint::GAIN, ['kind' => 'flow', 'to' => 'estrategias/'.$top['strategy'], 'payload' => ['strategy' => $top['strategy']]],
                params: ['name' => (string) $top['name']], key: 'activate_strategy:'.$top['strategy'], why: (string) $top['summary'],
                money: (float) ($top['estimated'] ?? 0) > 0 ? (float) $top['estimated'] : null, ability: 'manageMarketing');
        }

        return $points;
    }
}
