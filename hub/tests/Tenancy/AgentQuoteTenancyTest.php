<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Quotes\Chat\QuoteAgentTools;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

require_once __DIR__.'/../Feature/Quotes/QuoteFixtures.php';

/*
 * El agente cotiza (K6, hub/CLAUDE.md §4): solo con los cotizadores de su espacio de trabajo. El cotizador de otro
 * negocio no aparece en la lista ni se puede usar con su ID.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $this->{$k} = compact('owner', 'ws');
    }
    $this->theirs = quoteCalculator($this->b['ws'], ['name' => 'Cotizador de B']);
});

function quoteTenancyTools(Workspace $ws): array
{
    return app(CurrentWorkspace::class)->run($ws, function () use ($ws) {
        $run = new AgentRun($ws, AgentSettings::current($ws->id), null, null, null, true);

        return collect(app(QuoteAgentTools::class)->for($run))->keyBy('name')->all();
    });
}

it('sin cotizadores propios no ofrece las herramientas aunque otro negocio tenga uno', function () {
    expect(quoteTenancyTools($this->a['ws']))->toBe([]);
});

it('la lista solo trae los suyos y el ID de otro negocio no sirve', function () {
    quoteCalculator($this->a['ws'], ['name' => 'Pintura A']);
    quoteCalculator($this->a['ws'], ['name' => 'Pisos A']);
    $tools = quoteTenancyTools($this->a['ws']);

    $list = app(CurrentWorkspace::class)->run($this->a['ws'], fn () => ($tools['list_quote_calculators']->handler)([]));
    expect(collect($list['calculators'])->pluck('name')->all())->toBe(['Pintura A', 'Pisos A']);

    expect(fn () => app(CurrentWorkspace::class)->run($this->a['ws'], fn () => ($tools['calculate_quote']->handler)([
        'calculator_id' => $this->theirs->publicId(), 'answers' => [['key' => 'area', 'value' => '20'], ['key' => 'tipo', 'value' => 'vinilo']],
    ])))->toThrow(InvalidArgumentException::class);
});
