<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Console;

use App\Analytics\Ch;
use App\Domain\Commerce\Projectors\SubscriptionProjector;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Console\WorkspaceOption;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Las suscripciones que llegaron antes de la 0.93.0 (`store_subscriptions`), del último evento que la tienda mandó de cada una. Con `--pending`
 * (lo que corre el programador cada hora) solo los espacios de trabajo que aún no se llenaron: después de actualizar nadie tiene que correrlo.
 * Repetirlo no cambia nada.
 */
final class FillSubscriptionsCommand extends Command
{
    public const FILLED = 'subscriptions_filled_at';

    protected $signature = 'igr:subscriptions:fill {--workspace=* : ws_…} {--pending : Solo los que aún no se llenaron}';

    protected $description = 'Guarda cómo está cada suscripción de la tienda, con los eventos que ya habían llegado';

    public function handle(SubscriptionProjector $projector, CurrentWorkspace $current): int
    {
        // El que falla se queda sin marcar y se intenta en la siguiente vuelta; los demás siguen.
        KeepGoing::each('subscriptions.fill', WorkspaceOption::resolve((array) $this->option('workspace')), function (Workspace $workspace) use ($projector, $current): void {
            if ((bool) $this->option('pending') && $workspace->setting(self::FILLED) !== null) {
                return;
            }
            $done = $current->run($workspace, fn (): int => $this->fill($workspace, $projector));
            // Solo esta clave, sin pisar los demás ajustes que alguien guarde al mismo tiempo.
            DB::update("UPDATE workspaces SET settings = JSON_SET(COALESCE(settings, '{}'), '$.".self::FILLED."', ?) WHERE id = ?", [now()->toIso8601String(), $workspace->id]);
            if ($done > 0) {
                $this->line(__(':name: :count suscripciones.', ['name' => (string) $workspace->name, 'count' => $done]));
            }
        }, fn (Workspace $workspace): array => ['workspace' => $workspace->id]);

        return self::SUCCESS;
    }

    private function fill(Workspace $workspace, SubscriptionProjector $projector): int
    {
        $sites = Site::query()->pluck('id', 'ch_id');
        if ($sites->isEmpty()) {
            return 0;
        }
        // Lo importado dice cómo estaba al llegar, con la fecha en que se creó la suscripción.
        $rows = Ch::forWorkspace($workspace)->select(
            "SELECT site_id, toString(properties.subscription_id) AS id, argMax(toString(properties), at) AS props, argMaxIf(contact_id, at, contact_id != '') AS contact, toString(max(at)) AS last
            FROM (SELECT site_id, properties, contact_id, if(source_type = 'import', received_at, occurred_at) AS at FROM events FINAL WHERE workspace_id = {workspace_id:UInt32} AND event LIKE 'subscription.%')
            GROUP BY site_id, id",
        );
        $done = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $people = $this->people(array_values(array_unique(array_filter(array_column($chunk, 'contact')))));
            foreach ($chunk as $row) {
                $site = $sites[(int) $row['site_id']] ?? null;
                $props = json_decode((string) $row['props'], true);
                if ($site === null || ! is_array($props)) {
                    continue;
                }
                DB::transaction(fn () => $projector->apply($workspace->id, $site, $props, $people[(string) $row['contact']] ?? null, CarbonImmutable::parse((string) $row['last'], 'UTC')));
                $done++;
            }
        }

        return $done;
    }

    /**
     * La persona de hoy: si su perfil se unió con otro, el que quedó; si se borró, ninguna.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function people(array $ids): array
    {
        $out = [];
        foreach (Contact::query()->whereKey($ids)->get(['id', 'merged_into_id']) as $contact) {
            $into = $contact;
            for ($i = 0; $i < 5 && $into?->merged_into_id !== null; $i++) {
                $into = Contact::query()->whereKey($into->merged_into_id)->first(['id', 'merged_into_id']);
            }
            if ($into !== null) {
                $out[$contact->id] = $into->id;
            }
        }

        return $out;
    }
}
