<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Analytics\Builders\KpiDailyBuilder;
use App\Analytics\Builders\SessionsBuilder;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Contacts\Jobs\RecalculateContactStats;
use App\Domain\Intelligence\Insights\InsightEngine;
use App\Domain\Intelligence\Predictions\Actions\RunPredictions;
use App\Domain\Intelligence\Rfm\RfmCalculator;
use App\Domain\Onboarding\Support\Verticals;
use App\Domain\Segments\Actions\ComputeSegmentsQuietly;
use App\Domain\Sites\Actions\UpdateBackfillState;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Queries\ReconciliationQuery;
use App\Domain\Sites\Support\SiteKeys;
use App\Domain\Workspaces\Actions\CreateWorkspace;
use App\Domain\Workspaces\Data\WorkspaceData;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\IngestStream;
use App\Support\Demo\DemoAdVisits;
use App\Support\Demo\DemoAgencySeeder;
use App\Support\Demo\DemoBrowsingWriter;
use App\Support\Demo\DemoServicesSeeder;
use App\Support\Demo\DemoStoreConsents;
use App\Support\Demo\DemoStoreGenerator;
use App\Support\Demo\DemoValidationSeeder;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Tienda colombiana de prueba (CLAUDE.md §6) que entra por el mismo pipeline
 * de ingesta que un backfill real (`--tipo=tienda`, por defecto), o un negocio
 * de servicios sin WooCommerce (`--tipo=servicios --vertical=health`,
 * DemoServicesSeeder: leads, citas, cotizaciones, conversaciones, formularios y
 * consentimiento). `--validacion` suma lo de la prueba de uso con clientes
 * (DemoValidationSeeder, docs/validacion-clientes.md §10). `--agencia` crea solo la demo de agencia
 * (DemoAgencySeeder). Con `--process`, la tienda registra además los consentimientos del checkout de una parte de
 * sus compradores (DemoStoreConsents), que la importación no crea. No se permite en producción.
 */
final class SeedDemoCommand extends Command
{
    protected $signature = 'igr:seed-demo
        {--tipo=tienda : tienda (WooCommerce, «Pinturas Demo») o servicios (sin tienda)}
        {--vertical=health : Con --tipo=servicios: health, professional, real_estate u otra vertical del asistente}
        {--contacts=300 : Con --tipo=servicios: contactos de la demo}
        {--workspace= : ws_… existente; si falta, crea «Pinturas Demo» con demo@growth.test}
        {--customers=2000}
        {--orders=10000}
        {--months=24}
        {--seed=2026}
        {--browsing=direct : Navegación demo: direct (directo a ClickHouse) o none}
        {--browsing-months=12 : Meses de navegación hacia atrás}
        {--process : Procesa el stream al terminar, arma sesiones, KPI, RFM y hallazgos, y muestra la conciliación}
        {--validacion : Suma lo de la prueba de uso con clientes: chats que esperan a una persona, la pregunta del agente, ventas por los chats y un WhatsApp de demostración que no envía}
        {--agencia : Solo la demo de agencia: «Agencia Demo» con agencia@growth.test, su negocio y tres clientes para el panel de agencia y la franja de soporte}';

    protected $description = 'Genera una tienda colombiana creíble (clientes, pedidos COP, festivos, PSE, Nequi, contraentrega) y la ingiere';

    public function handle(IngestStream $stream, CurrentWorkspace $current, UpdateBackfillState $backfill, ReconciliationQuery $reconciliation): int
    {
        if (app()->isProduction()) {
            $this->error('igr:seed-demo no se ejecuta en producción.');

            return self::FAILURE;
        }
        if ($this->option('agencia')) {
            return $this->agency();
        }
        $tipo = (string) $this->option('tipo');
        if (! in_array($tipo, ['tienda', 'servicios'], true)) {
            $this->error('--tipo debe ser tienda o servicios.');

            return self::FAILURE;
        }
        if ($tipo === 'servicios') {
            return $this->services();
        }

        $workspace = $this->workspace();
        if ($workspace === null) {
            return self::FAILURE;
        }

        return $current->run($workspace, function () use ($workspace, $stream, $backfill, $reconciliation): int {
            $site = Site::query()->where('host', 'demo.tienda.co')->first() ?? Site::query()->create([
                'workspace_id' => $workspace->id, 'platform' => 'woocommerce', 'name' => 'Tienda demo',
                'url' => 'https://demo.tienda.co', 'host' => 'demo.tienda.co', 'domains' => ['demo.tienda.co'],
                'public_key' => SiteKeys::publicKey(), 'secret' => SiteKeys::secret(), 'status' => Site::STATUS_CONNECTED,
                'timezone' => $workspace->timezone, 'currency' => 'COP', 'connected_at' => now(),
            ]);
            // ch_id es autoincremental fuera de la clave primaria: hay que leerlo de la base.
            $site->refresh();

            $until = CarbonImmutable::now('America/Bogota')->startOfHour();
            $generator = new DemoStoreGenerator($site->publicId(), $until, (int) $this->option('months'), (int) $this->option('seed'));
            $browsing = $this->option('browsing') === 'direct' ? $generator->withBrowsing((int) $this->option('browsing-months')) : null;
            $started = microtime(true);
            $buffer = [];
            $count = 0;
            foreach ($generator->events((int) $this->option('customers'), (int) $this->option('orders')) as $event) {
                $buffer[] = (string) json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (count($buffer) === 500) {
                    $stream->push($site, $workspace->ch_id, $buffer);
                    $count += 500;
                    $buffer = [];
                }
            }
            $stream->push($site, $workspace->ch_id, $buffer);
            $count += count($buffer);
            $this->info(sprintf('%d eventos generados y encolados en %.1f s.', $count, microtime(true) - $started));

            if ($browsing !== null) {
                $started = microtime(true);
                $rows = app(DemoBrowsingWriter::class)->write($workspace, $site, $browsing, $until->subMonths((int) $this->option('browsing-months'))->startOfDay());
                $this->info(sprintf('%d eventos de navegación escritos directo en ClickHouse en %.1f s.', $rows, microtime(true) - $started));
            }

            $from = $until->subMonths((int) $this->option('months'))->toDateString();
            $backfill->handle($site, [
                'status' => 'completed', 'from' => $from, 'phase' => 'done',
                'started_at' => now()->toIso8601String(), 'finished_at' => now()->toIso8601String(),
                'entities' => ['orders' => ['total' => (int) $this->option('orders'), 'sent' => (int) $this->option('orders')]],
                'reconciliation' => ['currency' => 'COP', 'generated_at' => $until->addMinute()->utc()->toIso8601String()] + $generator->reconciliation(),
            ]);

            if (! $this->option('process')) {
                $this->line('Procesa la cola con: php artisan igr:ingest:work --once');
                $this->line('Los consentimientos del checkout de la demo se registran con --process (la importación no los crea).');

                return $this->validation($workspace, 'store');
            }

            $started = microtime(true);
            Artisan::call('igr:ingest:work', ['--once' => true], $this->output);
            $this->info(sprintf('Ingesta procesada en %.1f s.', microtime(true) - $started));

            // Los contadores de compra de cada contacto (pedidos, total, primera y última compra) los llena un job en cola
            // unos segundos después: la demo los deja listos ya, antes del RFM y de la prueba de uso.
            $buyers = DB::table('orders')->where('workspace_id', $workspace->id)->whereNotNull('contact_id')->distinct()->pluck('contact_id');
            foreach ($buyers as $contactId) {
                RecalculateContactStats::dispatchSync($workspace->id, (string) $contactId);
            }

            // La importación no crea consentimiento: la demo registra las casillas del checkout que marcó una parte
            // de los compradores, con su prueba, para que las campañas tengan a quién llegar.
            $consents = app(DemoStoreConsents::class)->handle($workspace, $site);
            $this->info(sprintf('Consentimientos del checkout: %d por correo y %d por WhatsApp, de %d compradores.', $consents['email'], $consents['whatsapp'], $consents['buyers']));

            $started = microtime(true);
            $since = $until->subMonths(max((int) $this->option('months'), (int) $this->option('browsing-months')) + 1);
            app(SessionsBuilder::class)->build($workspace, $since, CarbonImmutable::now()->addDay());
            app(KpiDailyBuilder::class)->build($workspace, (int) $since->diffInDays(now()) + 2);
            app(RfmCalculator::class)->run($workspace);
            // Las que encoló la importación corren sin pedidos si la cola va en línea: «hoy tienes 0 clientes con 2 compras».
            app(RunPredictions::class)->handle($workspace, false);
            app(InsightEngine::class)->run($workspace);
            $this->info(sprintf('Sesiones, KPI diarios, RFM, predicciones y hallazgos listos en %.1f s.', microtime(true) - $started));
            $this->computeGroups($workspace);

            $result = $reconciliation->handle($site->fresh() ?? $site);
            $this->table(['Estado', 'WooCommerce', 'Hub', 'Total WC', 'Total hub', 'OK'], array_map(fn ($r) => [
                $r['status'], $r['wc_count'], $r['hub_count'], $r['wc_total'], $r['hub_total'], $r['ok'] ? '✓' : '✗',
            ], $result['rows'] ?? []));
            $ok = (bool) ($result['ok'] ?? false);
            $ok ? $this->info('Conciliación: coincide al 100%.') : $this->error('Conciliación: hay diferencias.');
            if (! $ok) {
                return self::FAILURE;
            }

            return $this->validation($workspace, 'store');
        });
    }

    /**
     * Los grupos de clientes, calculados aquí con los datos ya cargados (0.61.0): la demo no tiene quién atienda la cola,
     * y los que encoló la biblioteca al crear el negocio se calculaban antes de los datos (o nunca), así que se quedaban
     * en «Calculando…».
     */
    private function computeGroups(Workspace $workspace): void
    {
        $started = microtime(true);
        $result = app(ComputeSegmentsQuietly::class)->now($workspace);
        if ($result['computed'] + $result['failed'] > 0) {
            $this->info(sprintf('%d grupos de clientes calculados en %.1f s.', $result['computed'], microtime(true) - $started));
        }
        if ($result['failed'] > 0) {
            $this->warn(sprintf('%d grupos no se pudieron calcular: se calculan esta noche.', $result['failed']));
        }
    }

    /** La demo de agencia (DemoAgencySeeder): la cuenta, su negocio y tres clientes, sin duplicar al repetirse. */
    private function agency(): int
    {
        $result = app(DemoAgencySeeder::class)->handle();
        $this->line('Usuario de la agencia: '.DemoAgencySeeder::EMAIL.' / '.DemoAgencySeeder::PASSWORD.' (activa la 2FA al entrar).');
        if (! $result['created']) {
            $this->info('«'.DemoAgencySeeder::ACCOUNT.'» ya estaba lista: no se agregó nada.');
        } else {
            $this->info(sprintf('«%s» lista con %d clientes: %s.', DemoAgencySeeder::ACCOUNT, count($result['clients']),
                implode(', ', array_map(fn (Workspace $w) => $w->name, $result['clients']))));
        }
        $this->line('Abre el panel en /w/'.$result['own']->publicId().'/agencia y entra a un cliente para ver la franja de soporte.');

        return self::SUCCESS;
    }

    /** Negocio de servicios de prueba (sin WooCommerce): no pasa por la ingesta, va directo a las tablas. */
    private function services(): int
    {
        $vertical = (string) $this->option('vertical');
        if (! Verticals::valid($vertical) || $vertical === Verticals::STORE) {
            $this->error('--vertical debe ser una vertical de servicios: '.implode(', ', array_diff(Verticals::keys(), [Verticals::STORE])).'.');

            return self::FAILURE;
        }
        $started = microtime(true);
        $result = app(DemoServicesSeeder::class)->handle($vertical, max(20, (int) $this->option('contacts')), (int) $this->option('seed'));
        if ($result['created']) {
            app(DemoAdVisits::class)->handle($result['workspace']); // de qué anuncio vino cada cita (0.94.0)
        }
        $this->line('Usuario demo: demo@growth.test / demo-growth-2026 (activa la 2FA al entrar).');
        if (! $result['created']) {
            $this->info(sprintf('«%s» ya tenía datos: no se agregó nada.', $result['workspace']->name));
        }
        $this->info(sprintf('«%s» (%s): %d contactos, %d leads, %d citas, %d cotizaciones y %d conversaciones en %.1f s.', $result['workspace']->name, $result['workspace']->publicId(),
            $result['contacts'], $result['leads'], $result['appointments'], $result['quotes'], $result['conversations'], microtime(true) - $started));
        if ($result['created']) {
            $this->computeGroups($result['workspace']);
        }

        return $this->validation($result['workspace'], 'services');
    }

    /**
     * La prueba de uso con clientes (docs/validacion-clientes.md §5 y §10), solo con `--validacion`.
     *
     * @param  'store'|'services'  $kind
     */
    private function validation(Workspace $workspace, string $kind): int
    {
        if (! $this->option('validacion')) {
            return self::SUCCESS;
        }
        $result = app(DemoValidationSeeder::class)->handle($workspace, $kind, (int) $this->option('seed'));
        if (! $result['created']) {
            $this->info('La prueba de uso ya estaba lista en «'.$workspace->name.'»: no se agregó nada.');
        } else {
            $this->info(sprintf('Prueba de uso lista: %d chats esperan a una persona, %d chats más, %d ventas atribuidas y la pregunta «%s» en «Por revisar».',
                $result['handoffs'], $result['chats'], $result['sales'], DemoValidationSeeder::QUESTION));
            if ($kind === 'store' && $result['sales'] === 0) {
                $this->warn('No había pedidos procesados del mes pasado: corre la demo con --process para que la tarea 3 tenga cifras.');
            }
        }
        if ($result['person'] !== null) {
            $this->line('Tarea 5: busca a «'.$result['person'].'».');
        } else {
            $this->warn('Tarea 5: no hay un cliente con dos compras (o un lead de WhatsApp) para renombrar; elige a alguien de la lista.');
        }
        $this->line('El WhatsApp es de demostración: responder no envía nada.');

        return self::SUCCESS;
    }

    private function workspace(): ?Workspace
    {
        if ($this->option('workspace')) {
            $ws = Workspace::findByPublicId((string) $this->option('workspace'));
            if ($ws === null) {
                $this->error('No existe ese espacio de trabajo.');
            }

            return $ws;
        }
        $user = User::query()->firstOrCreate(['email' => 'demo@growth.test'], ['name' => 'Dueño demo', 'password' => Hash::make('demo-growth-2026')]);
        $existing = $user->workspaces()->where('workspaces.name', 'Pinturas Demo')->first();
        if ($existing instanceof Workspace) {
            return $this->withDemoPlan($existing);
        }
        $this->line('Usuario demo: demo@growth.test / demo-growth-2026 (activa la 2FA al entrar).');

        return $this->withDemoPlan(app(CreateWorkspace::class)->handle($user, new WorkspaceData(name: 'Pinturas Demo', industry: 'ferreteria_pinturas')));
    }

    /** Sin plan, la tienda demo quedaría en el plan gratuito (S3): lleva el plan Pro para mostrar todos los módulos. */
    private function withDemoPlan(Workspace $workspace): Workspace
    {
        if (PlanCatalog::ensure('pro')) {
            DB::table('accounts')->where('id', $workspace->account_id)->whereNull('plan_id')->update(['plan_id' => 'pro', 'updated_at' => now()]);
            app(PlanResolver::class)->refresh($workspace);
        }

        return $workspace;
    }
}
