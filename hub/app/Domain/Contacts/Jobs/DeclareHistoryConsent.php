<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Jobs;

use App\Analytics\Ch;
use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Consent\Support\ConsentDeclaration;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactImport;
use App\Domain\Segments\Actions\ComputeSegmentsQuietly;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Consentimiento declarado para el historial que importó el plugin (auditoría F7, cumplimiento.md §3.1). La
 * importación histórica no crea consentimiento: el dueño declara aquí de dónde salió, cómo se obtuvo y su fecha, y
 * se registra con esa evidencia solo para los contactos de ese historial (sus pedidos o clientes importados del
 * sitio) que tienen la dirección del canal. Nunca a quien revocó o se dio de baja.
 *
 * Desde la 0.84.0 trabaja por tramos, en orden, y guarda con cada uno por dónde va (`mapping.after`, la última persona): pasado
 * `$budget` sigue en otro job, y si el servidor se reinicia, otro intento sigue desde ahí. Con más de unas 8.400 se cortaba a
 * los 30 minutos y quedaba «En curso» para siempre. Nadie entra a una automatización por esto, como en `ImportContacts`.
 */
final class DeclareHistoryConsent implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    /** Solo se repite si el proceso se corta (el servidor se reinicia); con un error queda como fallida, sin repetir. */
    public int $tries = 3;

    public int $maxExceptions = 1;

    /** Las personas del historial importado de ese sitio (eventos con `source.type = import`). */
    private const HISTORY = "FROM events WHERE workspace_id = {workspace_id:UInt32} AND site_id = {site:UInt32} AND source_type = 'import'
        AND event IN ('order.created', 'order.paid', 'customer.registered') AND contact_id != ''";

    /** Con su valor aquí y no en el constructor: un trabajo encolado por una versión anterior llega sin ellos. */
    public int $budget = 1200;

    public int $chunk = 1000;

    /** @param  int  $budget  segundos que trabaja antes de seguir en otro job */
    public function __construct(public string $workspaceIdValue, public string $importId, int $budget = 1200, int $chunk = 1000)
    {
        [$this->budget, $this->chunk] = [$budget, $chunk];
        $this->onQueue('analytics'); // job largo: lo atiende la conexión redis-long (hub/CLAUDE.md §15)
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(RecordConsent $consents, RecordAuditLog $audit, CurrentWorkspace $current): void
    {
        $import = ContactImport::query()->findOrFail($this->importId);
        if (in_array($import->status, ['completed', 'failed'], true)) {
            return;
        }
        $workspace = $current->get();
        $started = microtime(true);
        $totals = $import->totals ?? ['rows' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'invalid' => 0, 'consents' => 0];
        $after = $import->mapping['after'] ?? '';
        $status = 'completed';
        $errors = [];
        try {
            $declaration = ConsentDeclaration::validate($import->consent);
            $site = Site::query()->findOrFail((string) $import->getAttribute('site_id'));
            if ($after === '') {
                $totals['rows'] = self::people($workspace, $site);
            }
            $import->forceFill(['status' => 'running', 'totals' => $totals])->save();
            while (($ids = self::next($workspace, $site, $after, $this->chunk)) !== []) {
                $totals = $this->declare($consents, $workspace, $import, $site, $declaration, $ids, $totals);
                $after = (string) end($ids);
                if (count($ids) === $this->chunk && microtime(true) - $started >= $this->budget) {
                    self::dispatch($this->workspaceIdValue, $this->importId, $this->budget, $this->chunk);

                    return;
                }
            }
            // Los perfiles que ya se unieron a otro no cuentan.
            $totals['rows'] = $totals['updated'] + $totals['skipped'];
        } catch (Throwable $e) {
            report($e);
            $status = 'failed';
            $errors[] = self::stopped();
            $totals = $import->fresh()->totals ?? $totals; // sin contar el tramo que no se guardó
        }

        $import->forceFill(['status' => $status, 'totals' => $totals, 'errors' => $errors, 'mapping' => [], 'finished_at' => now()])->save();
        $audit->handle('contacts.history_consent_declared', $import, ['totals' => $totals, 'channels' => $import->consent['channels'] ?? [], 'legal_basis' => $import->consent['legal_basis'] ?? null], $workspace->id, null, $import->getAttribute('user_id'));
        if ($totals['consents'] > 0) {
            app(ComputeSegmentsQuietly::class)->all($workspace);
        }
    }

    /** Se acabó el tiempo o la memoria: la declaración no se queda «En curso». */
    public function failed(?Throwable $e = null): void
    {
        $import = ContactImport::query()->withoutGlobalScopes()->where('workspace_id', $this->workspaceIdValue)->find($this->importId);
        if ($import === null || in_array($import->status, ['completed', 'failed'], true)) {
            return;
        }
        $import->forceFill(['status' => 'failed', 'errors' => [self::stopped()], 'mapping' => [], 'finished_at' => now()])->save();
    }

    /** @return array{row: int, message: string, kind: string} */
    private static function stopped(): array
    {
        return ['row' => 0, 'message' => __('La declaración se detuvo antes de terminar. Vuelve a intentarlo: lo que ya quedó registrado no se repite.'), 'kind' => 'stopped'];
    }

    /**
     * Un tramo: los permisos y por dónde va quedan juntos o no queda ninguno.
     *
     * @param  array{channels: list<string>, source: string, legal_basis: string, date: string}  $declaration
     * @param  list<string>  $ids
     * @param  array<string, int>  $totals
     * @return array<string, int> con este tramo sumado
     */
    private function declare(RecordConsent $consents, Workspace $workspace, ContactImport $import, Site $site, array $declaration, array $ids, array $totals): array
    {
        $at = CarbonImmutable::parse($declaration['date'])->startOfDay();
        $evidence = ['import_id' => $import->publicId(), 'scope' => 'history', 'site_id' => $site->id, 'declared_source' => $declaration['source'], 'legal_basis' => $declaration['legal_basis']];

        return $consents->together($workspace, fn (): array => DB::transaction(function () use ($consents, $workspace, $import, $declaration, $ids, $at, $evidence, $totals): array {
            $people = Contact::query()->whereIn('id', $ids)->whereNull('merged_into_id')->get(['id', 'email_bidx', 'phone_bidx']);
            $blocked = ConsentDeclaration::blocked($workspace->id, $people->mapWithKeys(fn (Contact $c) => [$c->id => ['id' => $c->id, 'email' => $c->email_bidx, 'phone' => $c->phone_bidx]])->all());
            foreach ($people as $contact) {
                $granted = 0;
                foreach (array_diff($declaration['channels'], $blocked[$contact->id]) as $channel) {
                    $reachable = $channel === 'email' ? $contact->email_bidx !== null : $contact->phone_bidx !== null;
                    if ($reachable && $consents->handle($workspace, $contact->id, $channel, 'marketing', 'granted', 'import', null, $at, $evidence)) {
                        $granted++;
                    }
                }
                $totals['consents'] += $granted;
                $totals[$granted > 0 ? 'updated' : 'skipped']++;
            }
            $import->forceFill(['totals' => $totals, 'mapping' => ['after' => (string) end($ids)]])->save();

            return $totals;
        }));
    }

    private static function people(Workspace $workspace, Site $site): int
    {
        return (int) (Ch::forWorkspace($workspace)->select('SELECT uniqExact(contact_id) AS n '.self::HISTORY, ['site' => $site->ch_id])[0]['n'] ?? 0);
    }

    /** @return list<string> las siguientes personas del historial, en orden */
    private static function next(Workspace $workspace, Site $site, string $after, int $limit): array
    {
        return array_map(fn (array $r) => (string) $r['contact_id'], Ch::forWorkspace($workspace)->select(
            'SELECT DISTINCT contact_id '.self::HISTORY.' AND contact_id > {after:String} ORDER BY contact_id LIMIT {limit:UInt32}',
            ['site' => $site->ch_id, 'after' => $after, 'limit' => $limit]));
    }
}
