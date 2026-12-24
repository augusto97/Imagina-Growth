<?php

declare(strict_types=1);

namespace App\Domain\Flows\Actions;

use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Library\LibraryDiscount;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\LibraryCopies;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Flows\Support\WaitingForMeta;
use App\Domain\Flows\Watches\WatchRule;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Crea un flujo de la biblioteca (modulos.md M09: «activar en 1 clic»). Antes
 * lo ajusta al espacio de trabajo (LibraryAdapter: sin WhatsApp conectado se
 * quitan sus pasos) e instala las plantillas de correo que falten desde la
 * biblioteca de M08. Con `activate`, si el borrador es válido, se publica y se
 * activa; si no (p. ej. falta elegir la plantilla aprobada de WhatsApp), queda
 * en borrador con los pendientes. Con `whatsapp = false` se crea sin los pasos de
 * WhatsApp aunque haya un número conectado (las estrategias lo piden así cuando
 * Meta todavía no aprobó las plantillas y el correo puede hacer el trabajo).
 *
 * Los textos de WhatsApp de los pasos también salen de la biblioteca (0.28.0, revisión M1): con un número oficial se
 * envían a revisión de Meta (InstallLibraryTemplate) y, si se pidió activar, el flujo queda esperando
 * (`waiting_since`) y se activa solo cuando Meta los aprueba (ActivateWaitingFlows); con un WhatsApp no oficial
 * (Imagina Whats, Zender) quedan listos al instante y el flujo se activa de una vez.
 *
 * Una por negocio (0.84.0, revisión M11): si ya existe (sin archivar), se devuelve esa tal como está (`existing`), también si
 * dos personas la piden a la vez. Otra a propósito se hace con «Duplicar» (DuplicateFlow).
 *
 * Una que empieza porque algo no pasa (0.93.0) siempre queda en borrador, aunque se pida activarla: al prenderla la persona ve
 * a cuántos les está pasando ya y decide si también entran, y eso no se decide desde la biblioteca.
 *
 * `draft` (0.89.0) la deja como borrador para revisar («Dejar todo listo para mi oficio», `Onboarding\Kits`): no manda sus
 * textos a Meta ni toca las que el negocio ya tiene.
 */
final class CreateFlowFromLibrary
{
    /**
     * Flujos de la biblioteca que se excluyen entre sí: carrito y checkout abandonados, y la respuesta a un lead de
     * servicios (18) con las de su vertical que ya traen su propia respuesta (28 cursos y 29 propiedades).
     *
     * @var array<string, list<string>>
     */
    public const EXCLUSIVE = [
        'abandoned_cart' => ['abandoned_checkout'], 'abandoned_checkout' => ['abandoned_cart'],
        'service_lead' => ['enrollment_followup', 'property_interest'],
        'enrollment_followup' => ['service_lead'], 'property_interest' => ['service_lead'],
    ];

    public function __construct(
        private readonly SaveFlow $save,
        private readonly PublishFlow $publish,
        private readonly ChangeFlowStatus $status,
        private readonly CurrentWorkspace $current,
        private readonly InstallLibraryTemplate $installWhatsapp,
    ) {}

    /**
     * `waiting`: no se activó porque Meta todavía revisa sus textos de WhatsApp; se activa solo cuando los aprueba.
     * `existing`: ya la tenía; no se creó ni se cambió nada.
     *
     * @param  int|array<string, mixed>|null  $discount  el porcentaje del cupón, o el cupón entero (`{kind, amount, expires_in_days}`); 0, sin
     *                                                   descuento; null, el de la biblioteca (LibraryDiscount)
     * @return array{flow: Flow, issues: array<string, list<string>>, activated: bool, waiting: bool, existing: bool}
     *
     * @throws InvalidFlow
     */
    public function handle(string $key, bool $activate, ?string $userId = null, ?bool $whatsapp = null, int|array|null $discount = null): array
    {
        return $this->once($key, fn (Workspace $workspace, array $definition): array => $this->create($workspace, $definition, $activate, $userId, $whatsapp, $discount));
    }

    /**
     * La automatización como borrador para revisar (0.89.0): sus textos de WhatsApp quedan guardados sin enviarlos a Meta y las
     * parecidas que el negocio ya tiene no cambian (solo ella las respeta). Si todavía no conecta ningún canal, conserva sus
     * mensajes de WhatsApp: el oficio se elige antes de conectar el número, y sin ellos quedaría vacía.
     *
     * @return array{flow: Flow, issues: array<string, list<string>>, activated: bool, waiting: bool, existing: bool}
     *
     * @throws InvalidFlow
     */
    public function draft(string $key, ?string $userId = null): array
    {
        return $this->once($key, fn (Workspace $workspace, array $definition): array => $this->create($workspace, $definition, false, $userId, null, null, review: true));
    }

    /**
     * @param  callable(Workspace, array<string, mixed>): array{flow: Flow, issues: array<string, list<string>>, activated: bool, waiting: bool}  $create
     * @return array{flow: Flow, issues: array<string, list<string>>, activated: bool, waiting: bool, existing: bool}
     *
     * @throws InvalidFlow
     */
    private function once(string $key, callable $create): array
    {
        $definition = FlowLibrary::find($key);
        if ($definition === null || $definition['graph'] === null) {
            throw new InvalidFlow(['key' => __('Esa automatización de la biblioteca todavía no está disponible.')]);
        }
        $workspace = $this->current->get();
        try {
            // Mirar si ya existe y crearla, bajo el mismo candado: dos clics o dos pestañas no dejan dos.
            return Cache::lock(RedisKey::for($workspace->id, "flow-library:{$key}"), 60)->block(15, function () use ($workspace, $key, $definition, $create): array {
                $flow = LibraryCopies::find($key);

                return $flow === null
                    ? $create($workspace, $definition) + ['existing' => false]
                    : ['flow' => $flow, 'issues' => [], 'activated' => $flow->isActive(), 'waiting' => $flow->waiting_since !== null, 'existing' => true];
            });
        } catch (LockTimeoutException) {
            throw new InvalidFlow(['key' => __('Esta automatización se está creando en este momento. Espera unos segundos y vuelve a intentarlo.')]);
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  int|array<string, mixed>|null  $discount
     * @param  bool  $review  un borrador para revisar: no manda nada a Meta ni cambia otras automatizaciones (0.89.0)
     * @return array{flow: Flow, issues: array<string, list<string>>, activated: bool, waiting: bool}
     *
     * @throws InvalidFlow
     */
    private function create(Workspace $workspace, array $definition, bool $activate, ?string $userId, ?bool $whatsapp, int|array|null $discount, bool $review = false): array
    {
        $activate = $activate && ($definition['trigger']['type'] ?? null) !== WatchRule::TYPE;
        $assume = $review && ! LibraryAdapter::hasWhatsapp($workspace->id) && ! LibraryAdapter::hasEmail($workspace->id) ? true : null;
        $definition = LibraryAdapter::forWorkspace($definition, $workspace->id, $whatsapp === false ? false : $assume, whatsappMarketing: $assume);
        $definition['graph'] = LibraryDiscount::apply((array) $definition['graph'], $discount);
        foreach ((array) $definition['graph']['nodes'] as $node) {
            $template = $node['config']['template_key'] ?? null;
            $channel = $node['type'] === 'send_email' ? 'email' : ($node['type'] === 'send_sms' ? 'sms' : ($node['type'] === 'notify_team' ? (string) ($node['config']['channel'] ?? 'email') : null));
            if (is_string($template) && $channel !== null && LibraryAdapter::installable($template) && TemplateRef::resolve($workspace->id, $channel, null, $template) === null) {
                TemplateLibrary::install($workspace, $template, null, $userId);
            } elseif (is_string($template) && $node['type'] === 'send_whatsapp') {
                $this->whatsapp($workspace, $template, $userId, ! $review);
            }
        }
        $result = $this->save->handle(null, [
            'name' => $definition['name'],
            'description' => $definition['description'],
            'template_key' => $definition['key'],
            'trigger' => $definition['trigger'],
            'goal' => $definition['goal'],
            'reentry_policy' => $definition['reentry_policy'],
            'graph' => $definition['graph'],
        ], $userId);
        $flow = $result['flow'];
        $this->excludeSiblings($flow, ! $review);
        $activated = false;
        $waiting = false;
        $issues = $result['issues'];
        if ($activate && $issues !== []) {
            // Solo falta que Meta apruebe los textos de WhatsApp: queda esperando y se activa solo.
            $check = WaitingForMeta::check($workspace->id, (array) $definition['graph']);
            if ($check['pending'] !== [] && $check['blocked'] === []) {
                $flow->forceFill(['waiting_since' => now(), 'waiting_reason' => null])->save();
                $waiting = true;
            }
        }
        if ($activate && $issues === []) {
            $this->publish->handle($flow, $userId);
            try {
                $this->status->handle($flow->refresh(), Flow::ACTIVE);
                $activated = true;
            } catch (InvalidFlow $e) {
                // Sin el canal conectado queda publicado pero sin activar, con el motivo a la vista.
                $issues = ['channel' => [$e->getMessage()]];
            }
        }

        return ['flow' => $flow->refresh(), 'issues' => $issues, 'activated' => $activated, 'waiting' => $waiting];
    }

    /**
     * El texto de WhatsApp de un paso, de la biblioteca, si el espacio de trabajo no tiene uno listo: con número oficial
     * se envía a revisión de Meta (salvo `$submit = false`: queda guardado para enviarlo después); con uno no oficial queda
     * listo. Una falla de Meta no impide crear el flujo: el paso lo sigue pidiendo con el motivo.
     */
    private function whatsapp(Workspace $workspace, string $key, ?string $userId, bool $submit = true): void
    {
        $entry = TemplateLibrary::entry($key);
        if ($entry === null || $entry['channel'] !== 'whatsapp' || TemplateRef::resolve($workspace->id, 'whatsapp', null, $key) !== null) {
            return;
        }
        try {
            $this->installWhatsapp->handle($workspace, $key, null, $userId, submit: $submit);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Carrito y checkout abandonados se excluyen entre sí por defecto: quien deja el
     * checkout también deja el carrito, y no se le escribe dos veces por lo mismo.
     * Igual el lead de servicios con los de cursos y propiedades. Se cambia en la
     * configuración del flujo. Con `$both = false` solo lo respeta la nueva: la otra no cambia.
     */
    private function excludeSiblings(Flow $flow, bool $both = true): void
    {
        $siblings = self::EXCLUSIVE[$flow->template_key] ?? [];
        if ($siblings === []) {
            return;
        }
        $others = Flow::query()->whereIn('template_key', $siblings)->where('status', '!=', Flow::ARCHIVED)->where('id', '!=', $flow->id)->get();
        foreach ($others as $other) {
            $flow->exclusions = array_values(array_unique([...(array) $flow->exclusions, $other->id]));
            if ($both) {
                $other->forceFill(['exclusions' => array_values(array_unique([...(array) $other->exclusions, $flow->id]))])->save();
            }
        }
        $flow->save();
    }
}
