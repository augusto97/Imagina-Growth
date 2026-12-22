<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Blocks;

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Jobs\ActivateWaitingFlowsJob;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Strategies\Support\Previews;
use App\Domain\Strategies\Support\Requirement;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyNotReady;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use Illuminate\Support\Facades\DB;

/**
 * Un flujo de la biblioteca (modulos.md M09). Activar usa lo mismo que «activar en 1 clic» de la biblioteca
 * (CreateFlowFromLibrary, PublishFlow, ChangeFlowStatus); si el flujo ya existe (en pausa o publicado), lo reanuda en
 * lugar de crear otro. Nunca sale un WhatsApp con una plantilla sin aprobar.
 *
 * Los textos de WhatsApp que faltan salen de la biblioteca (0.28.0, revisión M1): al prender, con número oficial se
 * envían a revisión de Meta y el flujo queda esperando (`waiting`) hasta que los aprueba, y entonces se activa solo;
 * con un WhatsApp no oficial quedan listos al instante. Solo si un texto no tiene arreglo automático (Meta lo rechazó o
 * no está en la biblioteca) y hay correo, se crea solo con correo, como antes.
 */
final class FlowBlock implements StrategyBlock
{
    private const BAD_TEMPLATE = ['REJECTED', 'PAUSED', 'DISABLED'];

    /**
     * Lo que se sabe de cada flujo de la biblioteca (si existe y qué canales usa), una vez por proceso:
     * `FlowLibrary::find` arma los 36 grafos en cada llamada (~0,5 ms) y el catálogo lo preguntaba 2 o 3 veces por
     * estrategia en cada petición (unos 50 ms del Inicio y del catálogo).
     *
     * @var array<string, array{available: bool, name: string, uses: array{email: bool, whatsapp: bool, wa_keys: list<string>, wa_marketing_keys: list<string>, wa_utility: bool}}>
     */
    private static array $library = [];

    /** @param bool $optional un flujo de apoyo de la estrategia (no la bloquea si no se puede prender) */
    public function __construct(public readonly string $libraryKey, public readonly bool $optional = false) {}

    public function kind(): string
    {
        return 'flow';
    }

    public function requirements(StrategyContext $ctx, array $options = []): array
    {
        if ($this->optional) {
            return [];
        }
        $uses = $this->uses();
        $channel = match (true) {
            $uses['email'] && ($uses['whatsapp'] || $uses['wa_keys'] !== []) => 'channel',
            $uses['email'] => 'email',
            default => 'whatsapp',
        };
        $out = [new Requirement($channel, $channel === 'channel' ? $ctx->hasChannel('whatsapp', 'email') : $ctx->hasChannel($channel), true, 'canales')];
        if ($this->marketingBlocked($ctx)) {
            // Solo un WhatsApp no oficial: sus recordatorios de marketing no salen (cumplimiento.md §5.2). Con correo se
            // prende con él; sin otro canal y sin avisos de utilidad por WhatsApp, no se deja prender.
            $other = $uses['email'] && $ctx->hasChannel('email');
            $out[] = new Requirement('wa_official', false, ! $other && ! $uses['wa_utility'], 'conexiones?tarjeta=whatsapp',
                ['templates' => implode(', ', array_map(fn (string $k) => self::templateName($k), $uses['wa_marketing_keys']))]);
        }
        if ($this->usableWaKeys($ctx) !== [] && $ctx->hasChannel('whatsapp')) {
            $stuck = $this->stuckTemplates($ctx);
            $out[] = new Requirement('wa_templates', $stuck === [], ! ($uses['email'] && $ctx->hasChannel('email')), 'canales/plantillas-whatsapp',
                ['count' => count($stuck), 'templates' => implode(', ', array_map(fn (string $k) => self::templateName($k), $stuck))]);
        }

        return $out;
    }

    public function state(StrategyContext $ctx): BlockState
    {
        $flows = $ctx->flows($this->libraryKey);
        $refs = ['flows' => array_values($flows->pluck('id')->map(fn ($id) => (string) $id)->all())];
        $active = $flows->firstWhere('status', Flow::ACTIVE);
        if ($active !== null) {
            return BlockState::on('flujos/fl_'.$active->id, $this->problems($ctx, (string) $active->id), $refs);
        }
        $waiting = self::waitingFlow($flows);
        if ($waiting !== null) {
            return BlockState::waiting('flujos/fl_'.$waiting->id, ($waiting->waiting_reason ?? null) !== null ? ['template_rejected'] : [], $refs);
        }
        $paused = $flows->firstWhere('status', Flow::PAUSED);
        if ($paused !== null) {
            return BlockState::paused('flujos/fl_'.$paused->id, $refs);
        }
        $draft = $flows->first();

        return BlockState::off($draft !== null ? 'flujos/fl_'.$draft->id : 'flujos?tab=biblioteca', $refs);
    }

    public function activate(StrategyContext $ctx, array $options, ?string $userId): array
    {
        $flows = $ctx->flows($this->libraryKey);
        $active = $flows->firstWhere('status', Flow::ACTIVE);
        if ($active !== null) {
            return ['flows' => [(string) $active->id]];
        }
        $waiting = self::waitingFlow($flows);
        if ($waiting !== null) {
            // Ya espera a Meta: se vuelve a revisar por si los textos se aprobaron mientras tanto.
            ActivateWaitingFlowsJob::dispatchIfWaiting($ctx->id());

            return ['flows' => [(string) $waiting->id]];
        }
        $existing = $flows->firstWhere('status', Flow::PAUSED) ?? $flows->first();
        if ($existing !== null) {
            $flow = Flow::query()->findOrFail((string) $existing->id);
            $this->resume($flow, $userId);

            return ['flows' => [$flow->id]];
        }
        $whatsapp = $this->useWhatsapp($ctx);
        if ($whatsapp) {
            $failure = $this->prepareWhatsapp($ctx, $userId);
            if ($failure !== null) {
                // Meta no recibió los textos (conexión incompleta, rechazo al enviarlos): con correo sale solo por correo,
                // como antes; sin correo no se crea nada y se dice por qué.
                if (! ($this->uses()['email'] && $ctx->hasChannel('email'))) {
                    throw new StrategyNotReady($failure, [], ['whatsapp' => [$failure]], 'canales/plantillas-whatsapp');
                }
                $whatsapp = false;
            }
        }
        $result = app(CreateFlowFromLibrary::class)->handle($this->libraryKey, true, $userId, $whatsapp);
        if (! $result['activated'] && ! $result['waiting']) {
            throw new StrategyNotReady(__('strategies.errors.flow_pending'), [], $result['issues'], 'flujos/'.$result['flow']->publicId());
        }

        return ['flows' => [$result['flow']->id]];
    }

    public function pause(StrategyContext $ctx, ?string $userId): array
    {
        foreach ($ctx->flows($this->libraryKey)->where('status', Flow::ACTIVE) as $row) {
            app(ChangeFlowStatus::class)->handle(Flow::query()->findOrFail((string) $row->id), Flow::PAUSED);
        }
        // Pausar una que esperaba a Meta: ya no se activa sola cuando los textos queden aprobados.
        $waiting = self::waitingFlow($ctx->flows($this->libraryKey));
        if ($waiting !== null) {
            Flow::query()->whereKey((string) $waiting->id)->update(['waiting_since' => null, 'waiting_reason' => null]);
        }

        return [];
    }

    public function preview(StrategyContext $ctx): ?array
    {
        $definition = FlowLibrary::find($this->libraryKey);
        if ($definition === null || ! is_array($definition['graph'])) {
            return null;
        }

        return Previews::flow($ctx, $definition, $this->useWhatsapp($ctx));
    }

    /**
     * ¿El flujo existe en la biblioteca? Las estrategias de la biblioteca ampliada (§11.4) se declaran antes de que
     * su flujo exista: quedan «Próximamente» y se activan solas cuando el flujo llega a FlowLibrary.
     */
    public function available(): bool
    {
        return $this->library()['available'];
    }

    /** ¿Se puede prender ya (canal y plantillas)? Lo preguntan los flujos de apoyo, que no bloquean la estrategia. */
    public function ready(StrategyContext $ctx): bool
    {
        foreach ((new self($this->libraryKey))->requirements($ctx) as $requirement) {
            if ($requirement->blocks()) {
                return false;
            }
        }

        return true;
    }

    /**
     * ¿Se crea con los pasos de WhatsApp? Con el número conectado y todos sus textos aprobados o con arreglo automático
     * desde la biblioteca (se envían a Meta al prender y el flujo espera su aprobación).
     */
    public function useWhatsapp(StrategyContext $ctx): bool
    {
        return $ctx->hasChannel('whatsapp') && $this->stuckTemplates($ctx) === [];
    }

    /**
     * Los textos de WhatsApp del flujo que no están aprobados y no tienen arreglo automático: Meta los rechazó, pausó o
     * desactivó, no están en la biblioteca, o el número no puede crearlos solo (el oficial sin la conexión con Meta
     * completa). Los que esperan la revisión de Meta no cuentan: el flujo espera y se activa solo.
     *
     * @return list<string>
     */
    public function stuckTemplates(StrategyContext $ctx): array
    {
        return array_values(array_filter($this->missingTemplates($ctx), function (string $key) use ($ctx): bool {
            $entry = TemplateLibrary::entry($key);
            $status = $ctx->waTemplates()[$key] ?? null;

            return $entry === null || $entry['channel'] !== 'whatsapp' || in_array($status, self::BAD_TEMPLATE, true)
                || (! in_array($status, ['PENDING', 'IN_APPEAL'], true) && ! $ctx->waTextsInstallable());
        }));
    }

    /** El nombre legible de un texto de WhatsApp de la biblioteca («Carrito abandonado · recordatorio por WhatsApp»). */
    public static function templateName(string $key): string
    {
        $entry = TemplateLibrary::entry($key);

        return is_string($entry['name'] ?? null) ? $entry['name'] : $key;
    }

    /**
     * Instala los textos de WhatsApp que faltan desde la biblioteca: con número oficial se envían a revisión de Meta y
     * con uno no oficial quedan listos. Null si todos quedaron aprobados o en revisión; si no, el motivo en palabras.
     */
    private function prepareWhatsapp(StrategyContext $ctx, ?string $userId): ?string
    {
        foreach ($this->missingTemplates($ctx) as $key) {
            try {
                $result = app(InstallLibraryTemplate::class)->handle($ctx->workspace, $key, null, $userId);
            } catch (\Throwable $e) {
                report($e);

                return __('strategies.waTemplates.failed', ['name' => self::templateName($key)]);
            }
            $wa = $result['whatsapp'] ?? null;
            if (! is_array($wa) || ! in_array(strtoupper((string) ($wa['wa_status'] ?? '')), ['APPROVED', 'PENDING', 'IN_APPEAL'], true)) {
                return is_array($wa) && is_string($wa['message'] ?? null) ? $wa['message'] : __('strategies.waTemplates.failed', ['name' => self::templateName($key)]);
            }
        }

        return null;
    }

    /**
     * El flujo de la biblioteca que espera que Meta apruebe sus textos (borrador con `waiting_since`), si hay.
     *
     * @param  iterable<\stdClass>  $flows
     */
    private static function waitingFlow(iterable $flows): ?\stdClass
    {
        foreach ($flows as $flow) {
            if ($flow->status === Flow::DRAFT && ($flow->waiting_since ?? null) !== null) {
                return $flow;
            }
        }

        return null;
    }

    /**
     * Plantillas de WhatsApp del flujo que Meta todavía no aprobó en esta cuenta. Con solo un WhatsApp no oficial, las de
     * marketing no cuentan: esos pasos no se crean (LibraryAdapter) y no hace falta instalar sus textos.
     *
     * @return list<string>
     */
    public function missingTemplates(StrategyContext $ctx): array
    {
        return array_values(array_filter($this->usableWaKeys($ctx), fn (string $k) => ! $ctx->waTemplateApproved($k)));
    }

    /**
     * ¿El flujo tiene recordatorios de WhatsApp de marketing y el único WhatsApp no los manda (no oficial)? Esos pasos
     * quedan fuera y la estrategia lo dice («No sale por Imagina Whats»).
     */
    public function marketingBlocked(StrategyContext $ctx): bool
    {
        return $this->uses()['wa_marketing_keys'] !== [] && $ctx->waMarketingBlocked();
    }

    /** @return list<string> los textos de WhatsApp que el flujo puede usar en este espacio de trabajo */
    private function usableWaKeys(StrategyContext $ctx): array
    {
        $uses = $this->uses();

        return $this->marketingBlocked($ctx) ? array_values(array_diff($uses['wa_keys'], $uses['wa_marketing_keys'])) : $uses['wa_keys'];
    }

    /** @return array{email: bool, whatsapp: bool, wa_keys: list<string>, wa_marketing_keys: list<string>, wa_utility: bool} canales que usa el flujo de la biblioteca */
    public function uses(): array
    {
        return $this->library()['uses'];
    }

    /** El nombre del flujo en la biblioteca (lo que la estrategia crea), o la clave si no existe. */
    public function libraryName(): string
    {
        return $this->library()['name'];
    }

    /** @return array{available: bool, name: string, uses: array{email: bool, whatsapp: bool, wa_keys: list<string>, wa_marketing_keys: list<string>, wa_utility: bool}} */
    private function library(): array
    {
        if (self::$library === []) {
            // Toda la biblioteca de una vez: armarla cuesta lo mismo que buscar una sola clave.
            foreach ([...FlowLibrary::all(), ...FlowLibrary::extras()] as $flow) {
                $graph = $flow['graph'] ?? null;
                self::$library[(string) $flow['key']] = ['available' => is_array($graph), 'name' => (string) ($flow['name'] ?? $flow['key']), 'uses' => self::channelsOf(is_array($graph) ? $graph : [])];
            }
        }

        return self::$library[$this->libraryKey] ?? ['available' => false, 'name' => $this->libraryKey, 'uses' => self::channelsOf([])];
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return array{email: bool, whatsapp: bool, wa_keys: list<string>, wa_marketing_keys: list<string>, wa_utility: bool}
     */
    public static function channelsOf(array $graph): array
    {
        $email = false;
        $whatsapp = false;
        $keys = [];
        $marketing = [];
        $utility = false;
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            $type = (string) ($node['type'] ?? '');
            $config = (array) ($node['config'] ?? []);
            if ($type === 'send_whatsapp') {
                $whatsapp = true;
                $isMarketing = LibraryAdapter::isMarketingWhatsapp((array) $node);
                $utility = $utility || ! $isMarketing;
                if (is_string($config['template_key'] ?? null)) {
                    $keys[] = $config['template_key'];
                    if ($isMarketing) {
                        $marketing[] = $config['template_key'];
                    }
                }
            } elseif ($type === 'send_email' || ($type === 'notify_team' && ($config['channel'] ?? 'email') === 'email')) {
                $email = true;
            } elseif (in_array($type, ['channel_split', 'lead_followup', 'ai_reactivate'], true)) {
                $channels = (array) ($config['channels'] ?? []);
                $email = $email || in_array('email', $channels, true);
                $whatsapp = $whatsapp || in_array('whatsapp', $channels, true);
            }
        }

        return ['email' => $email, 'whatsapp' => $whatsapp, 'wa_keys' => array_values(array_unique($keys)), 'wa_marketing_keys' => array_values(array_unique($marketing)), 'wa_utility' => $utility];
    }

    /** @throws StrategyNotReady */
    private function resume(Flow $flow, ?string $userId): void
    {
        try {
            if ($flow->current_version_id === null || $flow->draftVersion() !== null && $flow->status === Flow::DRAFT) {
                $issues = app(SaveFlow::class)->issues($flow);
                if ($issues !== []) {
                    throw new StrategyNotReady(__('strategies.errors.flow_pending'), [], $issues, 'flujos/'.$flow->publicId());
                }
                if ($flow->draftVersion() !== null) {
                    app(PublishFlow::class)->handle($flow, $userId);
                }
            }
            // Al volver a encenderla no salen los mensajes que debían salir hace días (0.78.0).
            app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE, ChangeFlowStatus::STALE);
        } catch (InvalidFlow $e) {
            throw new StrategyNotReady($e->getMessage(), [], array_map(fn ($m) => is_array($m) ? array_values(array_map('strval', $m)) : [(string) $m], $e->errors), 'flujos/'.$flow->publicId());
        }
    }

    /**
     * Problemas del flujo activo: un canal que usa su versión publicada quedó caído, o Meta rechazó o pausó una de sus
     * plantillas de WhatsApp.
     *
     * @return list<string>
     */
    private function problems(StrategyContext $ctx, string $flowId): array
    {
        $graph = $ctx->remember('flow_graph:'.$flowId, function () use ($ctx, $flowId): array {
            $json = DB::table('flow_versions')->join('flows', 'flows.current_version_id', '=', 'flow_versions.id')
                ->where('flows.workspace_id', $ctx->id())->where('flows.id', $flowId)->value('flow_versions.graph');

            return is_string($json) ? (array) json_decode($json, true) : [];
        });
        $uses = self::channelsOf($graph);
        $channels = [];
        if ($uses['whatsapp'] || $uses['wa_keys'] !== []) {
            $channels[] = 'whatsapp';
        }
        if ($uses['email']) {
            $channels[] = 'email';
        }
        $problems = [];
        if (($problem = $ctx->channelProblem($channels)) !== null) {
            $problems[] = $problem;
        }
        foreach ($uses['wa_keys'] as $key) {
            if (in_array($ctx->waTemplates()[$key] ?? null, self::BAD_TEMPLATE, true)) {
                $problems[] = 'template_rejected';
                break;
            }
        }

        return $problems;
    }
}
