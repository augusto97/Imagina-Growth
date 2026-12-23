<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Actions;

use App\Analytics\Ch;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Privacy\Jobs\EraseActivity;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Los borrados que quedaron a medias antes de la 0.84.0: la persona se borró de MariaDB, ClickHouse no respondió y la
 * solicitud terminó «atendida: sin datos de esa persona» (o quedó pendiente, ya sin la persona) con su actividad todavía
 * guardada. Cada solicitud se revisa una sola vez.
 *
 * A quién falta borrar: los contactos que tienen actividad y ya no están en la base (los que se unieron a otro perfil sí
 * están, en la papelera). Se borra de verdad, así que ante la duda no se toca a nadie: solo cuentan los que no hicieron nada
 * después del último borrado del negocio (quien falta por otra razón, como una copia de seguridad restaurada, tiene
 * actividad después), y si aparecen muchos más de los que explican esas solicitudes se avisa en el registro y ya.
 */
final class LeftoverErasures
{
    /** Personas por solicitud que se dan por explicadas: ella y los perfiles que se habían unido al suyo. */
    private const PER_REQUEST = 10;

    /** Personas con actividad por página, para compararlas con la base. */
    private const PAGE = 5000;

    /** Lo que llegó mientras se borraba también cuenta como de antes. */
    private const MARGIN_MINUTES = 5;

    /**
     * Solicitudes de borrar sin revisar: sin persona y sin constancia de lo que se borró.
     *
     * @return Builder<DataRequest>
     */
    public static function unchecked(): Builder
    {
        return DataRequest::withoutWorkspaceScope()->where('kind', 'delete')->whereIn('status', [DataRequest::COMPLETED, DataRequest::PENDING])->whereNull('contact_id')
            ->whereNull('evidence->deleted')->whereNull('evidence->checked_at');
    }

    /** Revisa las solicitudes de un negocio. Devuelve cuántas personas faltaban por borrar del todo. */
    public function handle(Workspace $workspace, bool $dryRun = false): int
    {
        // Primero las que se dieron por atendidas: son las que se quedaron a medias y se volvieron a tocar.
        $requests = self::unchecked()->where('workspace_id', $workspace->id)->orderByRaw("status = 'completed' DESC")->orderBy('created_at')->get();
        $halfway = $requests->filter(fn (DataRequest $r) => $this->couldBeHalfway($workspace, $r))->values();
        $people = $halfway->isEmpty() ? [] : $this->people($workspace, $halfway);
        if ($dryRun) {
            return count($people);
        }
        if (count($people) > self::PER_REQUEST * $halfway->count()) {
            Log::warning('igr.privacy.leftovers_unclear', ['workspace' => $workspace->id, 'requests' => $halfway->count(), 'people' => count($people)]);
            $people = [];
        }
        if ($people !== []) {
            $request = $halfway->first();
            $evidence = $request->evidence ?? [];
            unset($evidence['result']);
            $request->forceFill([
                'status' => DataRequest::ERASING, 'completed_at' => null, 'evidence' => $evidence,
                'erase_pending' => ['contacts' => $people, 'anonymous' => $this->browsers($workspace, $people), 'audit' => true],
            ])->save();
            EraseActivity::dispatch($workspace->id, $request->id);
        }
        foreach ($requests as $request) {
            if ($request->status !== DataRequest::ERASING) {
                $request->forceFill(['evidence' => ($request->evidence ?? []) + ['checked_at' => now()->toIso8601String()]])->save();
            }
        }

        return count($people);
    }

    /**
     * Desde el panel siempre se pide para una persona de la base, así que sin ella quedó a medias. Las que escribieron desde
     * un formulario pudieron no estar nunca: solo cuentan si su correo o su teléfono quedó bloqueado, que es lo primero que
     * hace el borrado.
     */
    private function couldBeHalfway(Workspace $workspace, DataRequest $request): bool
    {
        $who = (string) $request->requester;
        if ($who === '') {
            return true;
        }
        $bidx = str_contains($who, '@') ? BlindIndex::email($workspace->id, $who) : BlindIndex::phone($workspace->id, $who);

        return Suppression::query()->where('value_bidx', $bidx)->exists();
    }

    /**
     * Contactos con actividad que ya no están en la base, quietos desde el último borrado.
     *
     * @param  Collection<int, DataRequest>  $requests
     * @return list<string>
     */
    private function people(Workspace $workspace, Collection $requests): array
    {
        $until = CarbonImmutable::parse((string) max([
            (string) DB::table('suppressions')->where('workspace_id', $workspace->id)->where('reason', Suppression::ERASED)->max('created_at'),
            ...$requests->map(fn (DataRequest $r) => CarbonImmutable::parse($r->completed_at ?? $r->getAttribute('created_at'))->utc()->format('Y-m-d H:i:s'))->all(),
        ]), 'UTC')->addMinutes(self::MARGIN_MINUTES)->format('Y-m-d H:i:s.v');
        // Los que están terminando de borrarse ahora mismo ya tienen su solicitud.
        $gone = [];
        $known = DataRequest::query()->where('status', DataRequest::ERASING)->get()->flatMap(fn (DataRequest $r) => $r->erase_pending['contacts'] ?? [])->flip()->all();
        $after = '';
        do {
            $page = array_map(fn (array $r) => (string) $r['id'], Ch::forWorkspace($workspace)->select(
                'SELECT id FROM (
                    SELECT contact_id AS id, received_at AS at FROM events WHERE workspace_id = {workspace_id:UInt32} AND contact_id > {after:String}
                    UNION ALL
                    SELECT contact_id AS id, linked_at AS at FROM identity_map WHERE workspace_id = {workspace_id:UInt32} AND contact_id > {after:String}
                 ) GROUP BY id HAVING max(at) <= {until:DateTime64(3)} ORDER BY id LIMIT '.self::PAGE,
                ['after' => $after, 'until' => $until],
            ));
            $here = $known;
            foreach (array_chunk($page, 1000) as $chunk) {
                foreach (Contact::query()->withTrashed()->whereIn('id', $chunk)->pluck('id') as $id) {
                    $here[(string) $id] = true;
                }
            }
            array_push($gone, ...array_values(array_filter($page, fn (string $id) => ! isset($here[$id]))));
            $after = (string) end($page);
        } while (count($page) === self::PAGE);

        return $gone;
    }

    /**
     * Los navegadores de esas personas, menos los que ya son de alguien que sigue en la base.
     *
     * @param  list<string>  $people
     * @return list<string>
     */
    private function browsers(Workspace $workspace, array $people): array
    {
        $rows = Ch::forWorkspace($workspace)->select(
            "SELECT DISTINCT anon FROM (
                SELECT anonymous_id AS anon FROM events WHERE workspace_id = {workspace_id:UInt32} AND has({ids:Array(String)}, contact_id)
                UNION ALL
                SELECT anonymous_id AS anon FROM identity_map WHERE workspace_id = {workspace_id:UInt32} AND has({ids:Array(String)}, contact_id)
             ) WHERE anon != '' LIMIT 5000",
            ['ids' => ExportContactData::chArray($people)],
        );
        $all = array_map(fn (array $r) => (string) $r['anon'], $rows);
        $taken = [];
        foreach (array_chunk($all, 1000) as $chunk) {
            array_push($taken, ...ContactIdentity::query()->where('type', 'anonymous_id')->whereIn('value', $chunk)->pluck('value')->map(fn ($v) => (string) $v)->all());
        }

        return array_values(array_diff($all, $taken));
    }
}
