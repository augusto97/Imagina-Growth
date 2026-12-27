<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Onboarding\Support\Verticals;
use App\Domain\Sites\Support\BusinessWebs;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Strategies\Models\WorkspaceStrategy;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;
use Throwable;

/**
 * Lo que las estrategias necesitan saber del espacio de trabajo, leído una sola vez por petición (y de forma perezosa:
 * solo lo que pregunta alguna estrategia). Corre con el espacio de trabajo activo (CurrentWorkspace): los modelos con
 * BelongsToWorkspace ya vienen filtrados, y las consultas con DB::table filtran por `workspace_id` a mano.
 */
final class StrategyContext
{
    /** @var array<string, mixed> */
    private array $memo = [];

    public function __construct(public readonly Workspace $workspace) {}

    public static function for(Workspace $workspace): self
    {
        return new self($workspace);
    }

    /**
     * Memoriza un valor del contexto (también lo usan los bloques para sus propios datos).
     *
     * @template T
     *
     * @param  Closure(): T  $compute
     * @return T
     */
    public function remember(string $key, Closure $compute): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $compute();
        }

        return $this->memo[$key];
    }

    /** Olvida lo leído (después de activar o pausar, para presentar el estado nuevo). */
    public function fresh(): self
    {
        return new self($this->workspace);
    }

    public function id(): string
    {
        return $this->workspace->id;
    }

    // ── Sitios ─────────────────────────────────────────────────────────────

    /** @return Collection<int, \stdClass> sitios no desconectados, del más viejo al más nuevo */
    public function sites(): Collection
    {
        return $this->remember('sites', fn () => DB::table('sites')->where('workspace_id', $this->id())->where('status', '!=', 'disconnected')
            ->orderBy('created_at')->get(['id', 'host', 'platform', 'install', 'status', 'backfill_state']));
    }

    /** @return Collection<int, \stdClass> */
    public function connectedSites(): Collection
    {
        return $this->sites()->whereIn('status', ['connected', 'degraded'])->values();
    }

    public function hasSite(): bool
    {
        return $this->connectedSites()->isNotEmpty();
    }

    /** ¿Hay una tienda que nos mande sus pedidos? La que se conectó con la línea de código vende, pero no los manda (0.95.0). */
    public function hasStore(): bool
    {
        return $this->connectedSites()->contains(fn (\stdClass $s): bool => self::ordersFrom($s));
    }

    /**
     * ¿Alguna de sus webs puede eso (`SiteCapabilities`)? Verdadero si todavía no se sabe (`BusinessWebs`): sin una web conectada, o con un WordPress que
     * puede tener su tienda mañana, todo sigue como siempre.
     */
    public function webCan(string $what): bool
    {
        // La que se está conectando con la línea de código también cuenta (`Site::answers`): ya se sabe con qué está hecha.
        $can = $this->remember('web_can', fn (): ?array => BusinessWebs::together($this->sites()->filter(fn (\stdClass $s): bool => $s->status !== 'pending' || SiteCapabilities::byLine((string) $s->install))));

        return $can === null || in_array($what, $can, true);
    }

    /** ¿Su web (la que ya contesta o, si no hay, la que se está conectando) va con la línea de código y no con nuestro plugin? */
    public function byLine(): bool
    {
        $webs = $this->hasSite() ? $this->connectedSites() : $this->sites();

        return $webs->isNotEmpty() && $webs->every(fn (\stdClass $s): bool => SiteCapabilities::byLine((string) $s->install));
    }

    private static function ordersFrom(\stdClass $site): bool
    {
        return in_array(SiteCapabilities::ORDERS, SiteCapabilities::from((string) $site->install, (string) $site->platform), true);
    }

    /**
     * ¿Hay una tienda que cree los cupones (0.84.0)? Sin nada conectado todavía, la habrá si el negocio vende productos: la estrategia se
     * describe como va a quedar al conectarla.
     */
    public function canGiveCoupons(): bool
    {
        return $this->hasStore() || (! $this->hasSite() && ! $this->speaksServices());
    }

    /** El primer sitio conectado (la tienda si se pide y existe). */
    public function siteId(bool $preferStore = false): ?string
    {
        $sites = $this->connectedSites();
        $site = $preferStore ? ($sites->first(fn (\stdClass $s): bool => self::ordersFrom($s)) ?? $sites->first()) : $sites->first();

        return $site !== null ? (string) $site->id : null;
    }

    /** Un sitio creado que todavía no termina de conectarse (para llevar a su detalle). */
    public function pendingSiteId(): ?string
    {
        $site = $this->sites()->first();

        return $site !== null && ! $this->hasSite() ? (string) $site->id : null;
    }

    /** @return array{status: string|null, progress: float|null, site_id: string|null} la importación del sitio más avanzado */
    public function import(): array
    {
        return $this->remember('import', function (): array {
            $best = ['status' => null, 'progress' => null, 'site_id' => null];
            foreach ($this->connectedSites() as $site) {
                $state = is_string($site->backfill_state) ? (array) json_decode($site->backfill_state, true) : [];
                $status = is_string($state['status'] ?? null) ? $state['status'] : null;
                if ($status === null || $best['status'] === 'completed') {
                    continue;
                }
                $total = 0;
                $sent = 0;
                foreach ((array) ($state['entities'] ?? []) as $e) {
                    $total += (int) ($e['total'] ?? 0);
                    $sent += (int) ($e['sent'] ?? 0);
                }
                $best = ['status' => $status, 'progress' => $total > 0 ? round($sent / $total, 4) : null, 'site_id' => (string) $site->id];
            }

            return $best;
        });
    }

    /** El historial está importado (o no hay nada que importar: un sitio sin WooCommerce no tiene pedidos). */
    public function historyImported(): bool
    {
        if ($this->import()['status'] === 'completed') {
            return true;
        }

        return $this->hasSite() && ! $this->hasStore() && $this->import()['status'] === null;
    }

    // ── Canales ────────────────────────────────────────────────────────────

    /** @return array<string, string> canal → `active` (hay una cuenta activa, o que Meta reconecta sola) o `down` (solo cuentas caídas) */
    public function channels(): array
    {
        return $this->remember('channels', function (): array {
            $out = [];
            foreach (DB::table('channel_accounts')->where('workspace_id', $this->id())->where('provider', '!=', ChannelAccount::MAILBOX)->get(['channel', 'status']) as $row) {
                $channel = (string) $row->channel;
                if (in_array($row->status, ChannelAccount::CONNECTED, true)) {
                    $out[$channel] = 'active';
                } elseif (in_array($row->status, ['error', 'disconnected', 'paused'], true) && ($out[$channel] ?? null) !== 'active') {
                    $out[$channel] = 'down';
                }
            }

            return $out;
        });
    }

    public function hasChannel(string ...$channels): bool
    {
        foreach ($channels as $channel) {
            if (($this->channels()[$channel] ?? null) === 'active') {
                return true;
            }
        }

        return false;
    }

    public function channelDown(string $channel): bool
    {
        return ($this->channels()[$channel] ?? null) === 'down';
    }

    /**
     * El problema de un bloque prendido que usa esos canales: `channel_down` si uno quedó caído (Meta desconectó el
     * número, el correo falla), `no_channel` si ninguno está conectado; null si al menos uno funciona y ninguno cayó.
     *
     * @param  list<string>  $channels
     */
    public function channelProblem(array $channels): ?string
    {
        foreach ($channels as $channel) {
            if ($this->channelDown($channel)) {
                return 'channel_down';
            }
        }

        return $channels !== [] && ! $this->hasChannel(...$channels) ? 'no_channel' : null;
    }

    /**
     * El problema de un bloque prendido que escribe por WhatsApp con las plantillas elegidas en su pantalla (0.81.0):
     * `wa_template` si falta elegir una o Meta todavía no la aprueba, `template_rejected` si la rechazó o la pausó. Null si
     * todas se pueden enviar, o si no hay WhatsApp conectado (eso ya lo dice `channelProblem`).
     *
     * @param  list<string|null>  $templateIds
     */
    public function waTemplateProblem(array $templateIds): ?string
    {
        if (! $this->hasChannel('whatsapp')) {
            return null;
        }
        $problem = null;
        foreach (array_unique($templateIds) as $id) {
            $code = $id === null || TemplateRef::resolve($this->id(), 'whatsapp', $id, null) === null ? WhatsAppApproval::MISSING : (WhatsAppApproval::issue($this->id(), $id)['code'] ?? null);
            if (in_array($code, [WhatsAppApproval::REJECTED, WhatsAppApproval::PAUSED, WhatsAppApproval::DISABLED], true)) {
                return 'template_rejected';
            }
            $problem = $code !== null ? 'wa_template' : $problem;
        }

        return $problem;
    }

    /** El número de la cuenta de WhatsApp activa, solo dígitos (para el botón de WhatsApp del sitio). */
    public function whatsappNumber(): ?string
    {
        return $this->remember('wa_number', function (): ?string {
            $identity = DB::table('channel_accounts')->where('workspace_id', $this->id())->where('channel', 'whatsapp')->whereIn('status', ChannelAccount::CONNECTED)
                ->orderByDesc('is_default')->orderBy('created_at')->value('identity');
            $digits = preg_replace('/\D+/', '', (string) $identity) ?? '';

            return strlen($digits) >= 8 ? $digits : null;
        });
    }

    /**
     * Estado de las plantillas de WhatsApp por `library_key`: el de Meta (`APPROVED`, `PENDING`, `REJECTED`…) de la
     * plantilla enlazada, `unlinked` si la plantilla existe pero no tiene la de Meta elegida, o null si no existe.
     *
     * @return array<string, string>
     */
    public function waTemplates(): array
    {
        return $this->remember('wa_templates', function (): array {
            $rows = DB::table('templates as t')->leftJoin('wa_templates as w', fn ($j) => $j->on('w.id', '=', 't.wa_template_id')->where('w.workspace_id', $this->id()))
                ->where('t.workspace_id', $this->id())->where('t.channel', 'whatsapp')->where('t.status', '!=', 'archived')->whereNotNull('t.library_key')
                ->orderBy('t.updated_at')->get(['t.library_key', 'w.status']);
            $out = [];
            foreach ($rows as $row) {
                $status = $row->status !== null ? strtoupper((string) $row->status) : 'unlinked';
                // Si hay varias con la misma clave, gana la aprobada.
                if (($out[(string) $row->library_key] ?? null) !== 'APPROVED') {
                    $out[(string) $row->library_key] = $status;
                }
            }

            return $out;
        });
    }

    /**
     * ¿Los textos de WhatsApp de la biblioteca que faltan se crean solos al prender (0.28.0, revisión M1)? Con el número
     * oficial, si su conexión con Meta está completa (se envían a revisión); sin número oficial, con un WhatsApp que no
     * usa plantillas de Meta (Imagina Whats, Zender: quedan listos al instante). Misma elección de número que
     * InstallLibraryTemplate.
     */
    public function waTextsInstallable(): bool
    {
        return $this->remember('wa_texts_installable', function (): bool {
            $accounts = ChannelAccount::query()->where('workspace_id', $this->id())->where('channel', 'whatsapp')->whereIn('status', ChannelAccount::CONNECTED)
                ->orderByDesc('is_default')->orderBy('created_at')->get();
            $official = $accounts->firstWhere('provider', 'meta_cloud');
            if ($official !== null) {
                return $official->credential('waba_id') !== null && $official->credential('access_token') !== null;
            }
            foreach ($accounts as $account) {
                try {
                    if (! app(DriverRegistry::class)->capabilitiesOf($account)->templates) {
                        return true;
                    }
                } catch (Throwable) {
                    continue;
                }
            }

            return false;
        });
    }

    /**
     * ¿Hay WhatsApp conectado pero ninguno manda marketing? Solo un WhatsApp no oficial (Imagina Whats, Zender):
     * los recordatorios de marketing no salen por él (cumplimiento.md §5.2); los avisos de utilidad sí.
     */
    public function waMarketingBlocked(): bool
    {
        return $this->remember('wa_marketing_blocked', fn (): bool => $this->hasChannel('whatsapp') && ! LibraryAdapter::whatsappSendsMarketing($this->id()));
    }

    public function waTemplateApproved(string $libraryKey): bool
    {
        return ($this->waTemplates()[$libraryKey] ?? null) === 'APPROVED';
    }

    // ── Flujos y widgets ───────────────────────────────────────────────────

    /** @return Collection<int, \stdClass> todos los flujos de la biblioteca (también los archivados) */
    public function libraryFlows(): Collection
    {
        return $this->remember('flows', fn () => DB::table('flows')->where('workspace_id', $this->id())->whereNotNull('template_key')
            ->orderBy('created_at')->get(['id', 'status', 'template_key', 'current_version_id', 'waiting_since', 'waiting_reason']));
    }

    /** @return Collection<int, \stdClass> los flujos vivos (no archivados) de esa clave */
    public function flows(string $templateKey): Collection
    {
        return $this->libraryFlows()->where('template_key', $templateKey)->where('status', '!=', 'archived')->values();
    }

    /** @return Collection<int, \stdClass> widgets no archivados */
    public function widgets(): Collection
    {
        return $this->remember('widgets', fn () => DB::table('onsite_widgets')->where('workspace_id', $this->id())->where('status', '!=', 'archived')
            ->orderBy('created_at')->get(['id', 'kind', 'status', 'site_id']));
    }

    // ── Plan, IA y decisiones ──────────────────────────────────────────────

    public function module(string $module): bool
    {
        $this->remember('modules_loaded', function (): bool {
            try {
                // Pennant en una sola consulta para todos los módulos; después `allows()` lee de su memoria.
                Feature::for($this->workspace)->loadMissing(array_map(fn (string $m) => PlanResolver::feature($m), PlanCatalog::modules()));
            } catch (Throwable) {
                // Otro Entitlements (pruebas, sin Pennant): `allows()` responde igual, uno por uno.
            }

            return true;
        });

        return $this->remember('module:'.$module, fn () => app(Entitlements::class)->allows($this->workspace, $module));
    }

    public function aiAvailable(): bool
    {
        return $this->remember('ai', function (): bool {
            try {
                return app(AiGateway::class)->available($this->id());
            } catch (Throwable) {
                return false;
            }
        });
    }

    /** Por qué no hay IA (`AiAvailability::REASONS`), o null si la hay o no se pudo saber. */
    public function aiReason(): ?string
    {
        return $this->remember('ai_reason', function (): ?string {
            try {
                return app(AiAvailability::class)->reason($this->id());
            } catch (Throwable) {
                return null;
            }
        });
    }

    /** @return Collection<string, WorkspaceStrategy> */
    public function rows(): Collection
    {
        return $this->remember('rows', fn () => WorkspaceStrategy::query()->get()->keyBy('strategy_key'));
    }

    public function row(string $key): ?WorkspaceStrategy
    {
        return $this->rows()->get($key);
    }

    // ── Tipo de negocio ────────────────────────────────────────────────────

    /** Lo que eligió la persona en el asistente, o null. */
    public function declaredBusinessType(): ?string
    {
        return $this->remember('business_declared', fn () => WorkspaceOnboarding::query()->value('business_type'));
    }

    /** Lo que dicen los datos (WorkspaceFeatures): `store`, `services` o `both`; sin datos, `store`. */
    public function detectedBusinessType(): string
    {
        return $this->remember('business_detected', function (): string {
            $caps = app(WorkspaceFeatures::class)->for($this->workspace)['capabilities'];
            if ($caps['store'] === true && $caps['services'] === true) {
                return 'both';
            }

            return $caps['services'] === true ? 'services' : 'store';
        });
    }

    /** Lo elegido en el asistente; si no, lo que implica la vertical guardada; si no, lo que dicen los datos. */
    public function businessType(): string
    {
        $vertical = $this->workspace->getAttribute('vertical');

        return $this->declaredBusinessType()
            ?? (Verticals::valid(is_string($vertical) ? $vertical : null) ? Verticals::businessType((string) $vertical) : null)
            ?? $this->detectedBusinessType();
    }

    /** De qué hablan sus cifras (0.95.0, `WorkspaceFeatures::salesType`): una tienda que no nos manda sus pedidos vende en el chat, con leads, citas y cobros por enlace. */
    public function salesType(): string
    {
        $orders = $this->webCan(SiteCapabilities::ORDERS) || $this->remember('has_orders', fn (): bool => DB::table('orders')->where('workspace_id', $this->id())->exists());

        return (string) WorkspaceFeatures::salesType($this->businessType(), $orders);
    }

    /** Vende productos, pero en una web que no manda sus pedidos (0.95.0): sus ventas son los cobros por enlace, los leads ganados y lo que llega por la API. */
    public function sellsByChat(): bool
    {
        return $this->businessType() !== 'services' && $this->salesType() === 'services';
    }

    /**
     * A qué se dedica (docs/diseno/rediseno-v2.md §11.1): la guardada en el espacio de trabajo; si no, la que sugiere
     * su industria; si no, `store` para una tienda y `other` para servicios.
     */
    public function vertical(): string
    {
        return $this->remember('vertical', function (): string {
            $saved = $this->workspace->getAttribute('vertical');
            if (is_string($saved) && Verticals::valid($saved)) {
                return $saved;
            }
            $industry = $this->workspace->getAttribute('industry');
            $suggested = Verticals::fromIndustry(is_string($industry) ? $industry : null);
            $type = $this->declaredBusinessType() ?? $this->detectedBusinessType();
            if ($suggested !== null && ($type === 'both' || Verticals::businessType($suggested) === $type)) {
                return $suggested;
            }

            return $type === 'services' ? Verticals::OTHER : Verticals::STORE;
        });
    }

    /**
     * ¿La estrategia le sirve a este negocio? Por su tipo (tienda, servicios o los dos) y, si la estrategia es de
     * ciertas verticales, por la vertical del negocio (uno «tienda + servicios» también cuenta como tienda).
     */
    public function serves(StrategyDefinition $definition): bool
    {
        $type = $this->businessType();
        if ($type !== 'both' && ! in_array($type, $definition->businessTypes(), true)) {
            return false;
        }
        // La que empieza con un pedido o un carrito, en una web que no los manda (0.95.0): no aparece, y su requisito dice por qué.
        if (in_array('store', $definition->requires, true) && ! $this->webCan(SiteCapabilities::ORDERS)) {
            return false;
        }
        if ($definition->verticals === null) {
            return true;
        }
        $mine = $type === 'both' ? [$this->vertical(), Verticals::STORE] : [$this->vertical()];

        return array_intersect($mine, $definition->verticals) !== [];
    }

    /** Los textos van en su versión de servicios cuando el negocio solo vende servicios. */
    public function speaksServices(): bool
    {
        return $this->businessType() === 'services';
    }
}
