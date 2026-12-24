<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Onboarding\Models\BusinessKit;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Un oficio frente a un negocio (0.89.0): lo que comparten la vista previa, aplicarlo y deshacerlo. Corre con el espacio de
 * trabajo activo.
 */
final class KitRun
{
    public readonly KitLedger $ledger;

    public readonly StrategyContext $context;

    /** @var array<string, array{value: string, source: string|null, note: string|null}> lo que ya se sabía de cada dato (`KitAnswers`) */
    public readonly array $known;

    /** @var array<string, string> los datos que la persona acaba de escribir o de cambiar (vacío: lo borró) */
    public readonly array $typed;

    /** @var array<string, string> cada dato con su valor de ahora */
    public readonly array $values;

    private ?AgentSettings $agent = null;

    /** @var array<string, mixed> */
    private array $seen = [];

    /**
     * @param  BusinessKit|null  $row  la vigente de este oficio; null si nunca se aplicó o se deshizo
     * @param  array<string, string>  $answers  lo que llegó de «Completa estos datos»
     * @param  array<string, string>  $shown  lo que decía cada dato cuando la persona lo cambió: solo se reemplaza lo que vio
     */
    public function __construct(
        public readonly Workspace $workspace,
        public readonly Kit $kit,
        public readonly ?BusinessKit $row,
        public readonly ?string $userId = null,
        array $answers = [],
        private readonly array $shown = [],
    ) {
        $this->ledger = KitLedger::of($row);
        $this->context = StrategyContext::for($workspace);
        $this->known = KitAnswers::known($workspace, $kit, $row);
        $typed = [];
        foreach ($this->known as $key => $known) {
            // El horario de «Tu negocio» se cambia allá.
            if (array_key_exists($key, $answers) && $known['source'] !== 'hours' && ($value = KitAnswers::clean($answers[$key])) !== $known['value']) {
                $typed[$key] = $value;
            }
        }
        $this->typed = $typed;
        $this->values = array_replace(array_map(fn (array $k): string => $k['value'], $this->known), $typed);
    }

    /** ¿La persona vio completa esa parte de la ficha y la reescribió? Entonces se reemplaza; si no, lo suyo se agrega al final. */
    public function rewrites(string $key): bool
    {
        return isset($this->typed[$key]) && $this->known[$key]['source'] === 'profile' && ($this->shown[$key] ?? null) === $this->known[$key]['value'];
    }

    /** El texto con sus datos. */
    public function text(string $text): string
    {
        return KitText::fill($text, $this->values, $this->kit->labelsOfBlanks());
    }

    /**
     * Los datos que faltan de esa lista.
     *
     * @param  list<string>  $needs
     * @return list<string>
     */
    public function missing(array $needs): array
    {
        return array_values(array_filter($needs, fn (string $key): bool => trim($this->values[$key] ?? '') === ''));
    }

    /**
     * Lo que se lee una sola vez aunque lo pidan la casilla, el aviso y la lista.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function once(string $key, Closure $read): mixed
    {
        if (! array_key_exists($key, $this->seen)) {
            $this->seen[$key] = $read();
        }

        return $this->seen[$key];
    }

    /** Los ajustes del agente como están en el estudio (el borrador). Para leer: se cambian con `editAgent`. */
    public function agent(): AgentSettings
    {
        return $this->agent ??= AgentConfig::draft($this->workspace->id)->settings;
    }

    /** Vuelve a leer los ajustes del agente después de guardarlos por otro camino. */
    public function agentChanged(): void
    {
        $this->agent = null;
    }

    /**
     * Cambia los ajustes del agente **en su borrador**: los chats siguen con lo publicado hasta que alguien publique.
     *
     * @param  Closure(AgentSettings): void  $edit
     */
    public function editAgent(Closure $edit): void
    {
        DB::transaction(function () use ($edit): void {
            $published = AgentSettings::query()->where('workspace_id', $this->workspace->id)->lockForUpdate()->first() ?? AgentSettings::current($this->workspace->id);
            $edited = AgentConfig::overlay($published);
            $edit($edited);
            $published->fill(['workspace_id' => $this->workspace->id, 'updated_by' => $this->userId]);
            AgentConfig::storeDraft($published, $edited, $this->userId);
            $published->save();
        });
        $this->agentChanged();
    }
}
