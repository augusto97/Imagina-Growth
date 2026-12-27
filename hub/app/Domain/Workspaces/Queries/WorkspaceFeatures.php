<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Queries;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanEntitlements;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Cases\Support\CaseMenu;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Providers\ProviderRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Onboarding\Support\Verticals;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\BusinessWebs;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\NavTools;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Drivers\DatabaseDriver;
use Laravel\Pennant\Feature;
use Throwable;

/**
 * Lo que el menú del panel necesita saber de cada espacio de trabajo (docs/auditoria-2026-11.md U2):
 *
 * - `modules`: los módulos del plan que están activos (M21, `Entitlements::allows`).
 * - `capabilities.store`: tiene una web que vende productos (true: WooCommerce o, desde la 0.95.0, Shopify y Tiendanube con la línea de
 *   código), solo páginas (false) o todavía ninguna web (null).
 * - `capabilities.can`: lo que puede alguna de sus webs (`BusinessWebs`, 0.95.0); null si todavía no se sabe. Con eso el menú no ofrece lo que ahí no
 *   puede funcionar, y `capabilities.orders` dice si ve pedidos: de una web que los manda, de antes o por la API.
 * - `capabilities.services`: vende servicios (true) si el plan se mide por contactos, la industria es de
 *   servicios, tiene una web que no es una tienda o ya usa agenda o cotizador (o leads, si no tiene una tienda: desde la
 *   0.41.0 una tienda también lleva a sus posibles compradores en el embudo y eso no la vuelve de servicios); solo
 *   tienda (false) si tiene una tienda y nada de lo anterior; sin datos (null) si todavía no hay sitios.
 *
 * - `connections.site`: estado de la web para los «bloqueos que enseñan» del panel (docs/diseno/rediseno-v2.md §3):
 *   `connected` (algún sitio conectado o con fallas), `disconnected` (se conectó alguna vez y hoy no: sus datos
 *   siguen), `pending` (conexión empezada sin terminar) o `none`.
 * - `connections.channels`: los canales con una cuenta en uso (activa, en pausa o con error), sin repetir. Un canal de
 *   conversación (WhatsApp, Messenger, Instagram) desconectado que ya tiene conversaciones también cuenta: como la web
 *   desconectada, su historial sigue y la bandeja se abre con el aviso para reconectarlo.
 * - `connections.payments`: hay una pasarela activa (0.51.0); `connections.charges`: el negocio usa cobros, porque conectó
 *   una pasarela, ya tiene enlaces de pago (0.81.0) o recibe los avisos de su banco (0.96.0); `connections.sheets`: la plataforma ya puede conectar cuentas de
 *   Google, así que las listas ofrecen «Guardar en una hoja» (0.90.0); `connections.cases`: ya se abrió un caso, el formulario
 *   público está prendido o el negocio pidió ver «Casos» en el menú (0.91.0), o el agente los abre (0.93.0, `CaseMenu`).
 * - `upgrade_plans`: para cada módulo fuera del plan, el nombre del plan público más barato que lo incluye (del
 *   mismo tipo, tienda o servicios, cuando lo hay), para decir «disponible en el plan X».
 * - `business_type`: `store`, `services` o `both` para que el menú oculte lo que no aplica (rediseño v2 §11.1): lo
 *   elegido en el asistente; si no, lo que implica la vertical guardada; si no, lo que dicen los sitios y el uso
 *   (`capabilities`); null si todavía no hay ninguna señal (el menú muestra todo).
 * - `in_use` (0.15.0, docs/diseno/enfoque-v3.md §3): las herramientas de Estrategias que se usan (`NavTools`), para que
 *   el menú solo muestre esas (más las que la persona fijó).
 *
 * Calcula todo en pocas consultas para cualquier cantidad de espacios de trabajo (una agencia ve decenas en /api/me).
 *
 * @phpstan-type Features array{modules: list<string>, capabilities: array{store: bool|null, services: bool|null, can: list<string>|null, orders: bool|null}, connections: array{site: string, channels: list<string>, payments: bool, charges: bool, sheets: bool, cases: bool}, upgrade_plans: array<string, string>, business_type: string|null, in_use: list<string>}
 */
final class WorkspaceFeatures
{
    /** Industrias de `workspace.industries` que venden servicios, no productos. */
    public const SERVICE_INDUSTRIES = ['servicios_profesionales', 'salud_bienestar', 'educacion'];

    /** Canales que conversan en la bandeja (el correo y el SMS no). */
    public const CONVERSATION_CHANNELS = ['whatsapp', 'messenger', 'instagram'];

    public function __construct(private readonly Entitlements $entitlements, private readonly ProviderRegistry $providers) {}

    /**
     * De dónde salen sus ventas (0.95.0): las de su tipo de negocio, salvo que venda productos en una web que no nos manda sus pedidos (Shopify y las demás con
     * la línea de código). Ese cierra en el chat: sus cifras son los leads ganados, las citas y los cobros por enlace, como las de uno de servicios, y un
     * formulario de su web le deja un lead. De lo que vende se le sigue hablando como a una tienda.
     */
    public static function salesType(?string $businessType, ?bool $orders): ?string
    {
        return $businessType !== null && $orders === false ? 'services' : $businessType;
    }

    /** @return Features */
    public function for(Workspace $workspace): array
    {
        return $this->forMany(collect([$workspace]))[$workspace->id];
    }

    /**
     * @param  Collection<int, Workspace>  $workspaces
     * @return array<string, Features>
     */
    public function forMany(Collection $workspaces): array
    {
        if ($workspaces->isEmpty()) {
            return [];
        }
        $ids = $workspaces->map(fn (Workspace $w) => $w->id)->values()->all();
        $modules = PlanCatalog::modules();
        $stored = $this->storedModules($workspaces, $modules);

        $webs = Site::withoutWorkspaceScope()->whereIn('workspace_id', $ids)->where('status', '!=', Site::STATUS_DISCONNECTED)
            ->get(['id', 'workspace_id', 'install', 'platform', 'status', 'removed_at'])->groupBy('workspace_id');
        $usesServices = array_flip(array_map('strval', array_merge(
            DB::table('booking_services')->whereIn('workspace_id', $ids)->distinct()->pluck('workspace_id')->all(),
            DB::table('quote_calculators')->whereIn('workspace_id', $ids)->distinct()->pluck('workspace_id')->all(),
        )));
        $usesLeads = array_flip(array_map('strval', DB::table('leads')->whereIn('workspace_id', $ids)->distinct()->pluck('workspace_id')->all()));
        $planMetric = DB::table('accounts')->join('plans', 'plans.id', '=', 'accounts.plan_id')
            ->whereIn('accounts.id', $workspaces->pluck('account_id')->unique()->all())
            // Un plan sin volumen (el gratuito, el de la plataforma) no dice de qué tipo es el negocio.
            ->where('plans.included', '>', 0)
            ->pluck('plans.metric', 'accounts.id')->map(fn ($m) => (string) $m)->all();
        $siteState = $this->siteStates($ids);
        $channels = [];
        foreach (DB::table('channel_accounts')->whereIn('workspace_id', $ids)
            ->where(fn ($q) => $q->whereIn('status', [...ChannelAccount::CONNECTED, 'paused', 'error'])
                // Un canal de conversación que se desconectó conserva su historial: la bandeja se puede abrir (y avisa).
                ->orWhere(fn ($q) => $q->where('status', 'disconnected')
                    ->where(fn ($q) => $q->whereIn('channel', self::CONVERSATION_CHANNELS)->orWhere('provider', ChannelAccount::MAILBOX))
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('conversations')->whereColumn('conversations.channel_account_id', 'channel_accounts.id'))))
            // Una dirección que recibe correos (0.96.0) conversa y no envía: no es lo mismo que tener conectado el correo.
            ->selectRaw('workspace_id, IF(provider = ?, ?, channel) AS channel', [ChannelAccount::MAILBOX, ChannelAccount::MAILBOX])->distinct()->orderBy('channel')->get() as $row) {
            $channels[(string) $row->workspace_id][] = (string) $row->channel;
        }
        // Cobros (0.51.0): con una pasarela activa, «Cobrar» aparece en el chat; con una conectada o algún enlace, «Cobros»
        // sale en el menú (0.81.0).
        $payments = $charges = [];
        foreach (DB::table('payment_accounts')->whereIn('workspace_id', $ids)->selectRaw('DISTINCT workspace_id, status')
            ->unionAll(DB::table('payment_links')->whereIn('workspace_id', $ids)->selectRaw("DISTINCT workspace_id, 'link'"))->get() as $row) {
            $charges[(string) $row->workspace_id] = true;
            if ($row->status === 'active') {
                $payments[(string) $row->workspace_id] = true;
            }
        }
        // Y con los avisos del banco (0.96.0): quien cobra por transferencia tampoco tiene pasarela.
        foreach (DB::table('inbound_mailboxes')->whereIn('workspace_id', $ids)->where('bank_notices', true)->distinct()->pluck('workspace_id') as $id) {
            $charges[(string) $id] = true;
        }
        $sheets = $this->providers->configured(ConnectionProvider::Google);
        $cases = CaseMenu::used($ids);
        $catalog = null;
        $declared = $this->declaredBusinessTypes($ids);
        $inUse = NavTools::inUse($workspaces);
        $can = array_combine($ids, array_map(fn (string $id): ?array => BusinessWebs::together(($webs->get($id) ?? collect())->filter(fn (Site $web): bool => $web->answers())), $ids));
        // Quien no recibe pedidos de su web puede tenerlos de antes (se cambió de plataforma) o por la API: se siguen viendo.
        $without = array_keys(array_filter($can, fn (?array $what): bool => $what !== null && ! in_array(SiteCapabilities::ORDERS, $what, true)));
        $sold = $without === [] ? [] : array_flip(array_map('strval', DB::table('orders')->whereIn('workspace_id', $without)->distinct()->pluck('workspace_id')->all()));

        $out = [];
        foreach ($workspaces as $ws) {
            $sites = $webs->get($ws->id) ?? collect();
            $isShop = fn (Site $web): bool => SiteCapabilities::sells($web);
            $store = $sites->isEmpty() ? null : $sites->contains($isShop);
            $servicesSignal = ($planMetric[(string) $ws->account_id] ?? null) === 'contacts'
                || in_array($ws->getAttribute('industry'), self::SERVICE_INDUSTRIES, true)
                || ! $sites->every($isShop)
                || isset($usesServices[$ws->id])
                // El embudo es de todos (0.41.0): los leads solo dicen «servicios» donde no hay una tienda.
                || ($store !== true && isset($usesLeads[$ws->id]));

            $scope = $stored === null ? null : Feature::serializeScope($ws);
            $allowed = array_values(array_filter($modules, fn (string $m) => $scope !== null && isset($stored[$scope][$m])
                ? $stored[$scope][$m]
                : $this->entitlements->allows($ws, $m)));
            $missing = array_values(array_diff($modules, $allowed));
            if ($missing !== [] && $catalog === null) {
                $catalog = $this->publicPlans();
            }
            $services = $servicesSignal ? true : ($store === true ? false : null);
            $vertical = $ws->getAttribute('vertical');
            $out[$ws->id] = [
                'modules' => $allowed,
                'capabilities' => [
                    'store' => $store,
                    'services' => $services,
                    'can' => $can[$ws->id],
                    'orders' => $can[$ws->id] === null ? null : in_array(SiteCapabilities::ORDERS, $can[$ws->id], true) || isset($sold[$ws->id]),
                ],
                'business_type' => $declared[$ws->id]
                    ?? (is_string($vertical) && Verticals::valid($vertical) ? Verticals::businessType($vertical) : null)
                    ?? match (true) {
                        $store === true && $services === true => 'both',
                        $services === true => 'services',
                        $store === true => 'store',
                        default => null,
                    },
                'connections' => [
                    'site' => $siteState[$ws->id] ?? 'none',
                    'channels' => $channels[$ws->id] ?? [],
                    'payments' => isset($payments[(string) $ws->id]),
                    'charges' => isset($charges[(string) $ws->id]),
                    'sheets' => $sheets,
                    'cases' => isset($cases[(string) $ws->id]) || $ws->setting('cases.menu') === true || $ws->setting('cases.form.on') === true,
                ],
                'upgrade_plans' => $missing === [] ? [] : $this->upgradePlans($missing, $catalog ?? [], $planMetric[(string) $ws->account_id] ?? null),
                'in_use' => $inUse[$ws->id] ?? [],
            ];
        }

        return $out;
    }

    /**
     * El tipo de negocio elegido en el asistente (`workspace_onboarding.business_type`), en una sola consulta.
     *
     * @param  array<int, string>  $ids
     * @return array<string, string>
     */
    private function declaredBusinessTypes(array $ids): array
    {
        $rows = DB::table('workspace_onboarding')->whereIn('workspace_id', $ids)->whereNotNull('business_type')->pluck('business_type', 'workspace_id');
        $out = [];
        foreach ($rows as $workspaceId => $type) {
            if (in_array($type, WorkspaceOnboarding::BUSINESS_TYPES, true)) {
                $out[(string) $workspaceId] = (string) $type;
            }
        }

        return $out;
    }

    /**
     * Estado de la web de cada espacio de trabajo en una sola consulta.
     *
     * @param  array<int, string>  $ids
     * @return array<string, string>
     */
    private function siteStates(array $ids): array
    {
        $out = [];
        foreach (DB::table('sites')->whereIn('workspace_id', $ids)
            ->selectRaw("workspace_id, SUM(status IN ('connected', 'degraded')) AS live, SUM(connected_at IS NOT NULL) AS ever, SUM(status = 'pending') AS pending")
            ->groupBy('workspace_id')->get() as $row) {
            $out[(string) $row->workspace_id] = match (true) {
                (int) $row->live > 0 => 'connected',
                (int) $row->ever > 0 => 'disconnected',
                (int) $row->pending > 0 => 'pending',
                default => 'none',
            };
        }

        return $out;
    }

    /**
     * Planes públicos y vigentes, del más barato al más caro (los editados en el panel; sin tabla, los de la configuración).
     *
     * @return list<array{name: string, metric: string, modules: list<string>}>
     */
    private function publicPlans(): array
    {
        $rows = Plan::query()->offered()->orderBy('price_usd')->get(['name', 'metric', 'modules']);
        if ($rows->isNotEmpty()) {
            return array_values($rows->map(fn (Plan $p) => [
                'name' => (string) $p->name,
                'metric' => (string) $p->metric,
                'modules' => array_values(array_map('strval', (array) $p->modules)),
            ])->all());
        }
        $plans = [];
        foreach ((array) config('igr-plans.plans', []) as $def) {
            if (! is_array($def) || ! ($def['public'] ?? true) || ($def['archived'] ?? false) || isset($def['clients_included'])) {
                continue;
            }
            $plans[] = ['price' => (float) ($def['price_usd'] ?? 0), 'name' => (string) ($def['name'] ?? ''), 'metric' => (string) ($def['metric'] ?? 'orders'), 'modules' => array_values(array_map('strval', (array) ($def['modules'] ?? [])))];
        }
        usort($plans, fn (array $a, array $b) => $a['price'] <=> $b['price']);

        return array_values(array_map(fn (array $p) => ['name' => $p['name'], 'metric' => $p['metric'], 'modules' => $p['modules']], $plans));
    }

    /**
     * @param  list<string>  $missing
     * @param  list<array{name: string, metric: string, modules: list<string>}>  $plans
     * @return array<string, string>
     */
    private function upgradePlans(array $missing, array $plans, ?string $metric): array
    {
        $out = [];
        foreach ($missing as $module) {
            $with = array_values(array_filter($plans, fn (array $p) => in_array($module, $p['modules'], true)));
            $same = array_values(array_filter($with, fn (array $p) => Plan::comparable($metric, $p['metric'])));
            $plan = $same[0] ?? $with[0] ?? null;
            if ($plan !== null) {
                $out[$module] = $plan['name'];
            }
        }

        return $out;
    }

    /**
     * Los módulos ya guardados por Pennant para todos los espacios, con una consulta a su tabla. Pennant guarda en
     * memoria cada par (módulo, espacio) en una lista que recorre entera en cada lectura: con 40 espacios × 14 módulos
     * eso eran ~500 ms de CPU en cada /api/me (docs/rendimiento.md §2). Lo que falta (un espacio nuevo, un módulo
     * olvidado tras un cambio de plan) sigue por `Entitlements::allows`, que lo resuelve y lo guarda como siempre.
     * Sin el almacén de base de datos de Pennant o con otro Entitlements devuelve null y todo va por `allows`.
     *
     * @param  Collection<int, Workspace>  $workspaces
     * @param  list<string>  $modules
     * @return array<string, array<string, bool>>|null scope serializado → módulo → activo
     */
    private function storedModules(Collection $workspaces, array $modules): ?array
    {
        $store = (string) config('pennant.default');
        try {
            if (! $this->entitlements instanceof PlanEntitlements || ! Feature::store($store)->getDriver() instanceof DatabaseDriver) {
                return null;
            }
            $names = [];
            foreach ($modules as $module) {
                $names[PlanResolver::feature($module)] = $module;
            }
            $rows = DB::connection(config("pennant.stores.{$store}.connection"))->table((string) (config("pennant.stores.{$store}.table") ?? 'features'))
                ->whereIn('name', array_keys($names))
                ->whereIn('scope', $workspaces->map(fn (Workspace $w) => Feature::serializeScope($w))->values()->all())
                ->get(['name', 'scope', 'value']);
        } catch (Throwable) {
            return null;
        }
        $stored = [];
        foreach ($rows as $row) {
            // Como Pennant: activo es cualquier valor distinto de false.
            $stored[(string) $row->scope][$names[(string) $row->name]] = json_decode((string) $row->value, true) !== false;
        }
        // Los espacios con módulos sin guardar se resuelven juntos (una consulta y una inserción), no uno por uno.
        $missing = $workspaces->filter(fn (Workspace $w) => count($stored[Feature::serializeScope($w)] ?? []) < count($modules))->values();
        if ($missing->isNotEmpty()) {
            try {
                Feature::for($missing->all())->loadMissing(array_keys($names));
            } catch (Throwable) {
                // `allows()` los resuelve uno por uno.
            }
        }

        return $stored;
    }
}
