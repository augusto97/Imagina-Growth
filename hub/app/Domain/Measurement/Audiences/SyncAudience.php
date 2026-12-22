<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Audiences;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\Audiences\Models\AudienceMember;
use App\Domain\Measurement\Audiences\Models\AudienceSync;
use App\Domain\Measurement\Audiences\Platforms\AudiencePlatform;
use App\Domain\Measurement\Audiences\Platforms\AudiencePlatforms;
use App\Domain\Measurement\Audiences\Platforms\CreatesWithMembers;
use App\Domain\Measurement\Audiences\Platforms\RefreshesMembers;
use App\Domain\Measurement\Audiences\Platforms\ReportsMatchRate;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sincroniza un segmento con su audiencia de anuncios (hub/CLAUDE.md §11):
 * calcula quién debe estar (miembros del segmento que cumplen la regla de
 * consentimiento de AudienceEligibility y tienen correo o teléfono), lo compara
 * con lo último que se envió (`audience_members`) y manda solo las bajas y las
 * altas, por lotes. A quien cambió de correo o teléfono se le quitan los
 * identificadores viejos y se le suben los nuevos.
 *
 * Cada lote que la plataforma acepta queda registrado al momento: si un lote
 * falla, lo anterior ya cuenta y la próxima corrida retoma desde ahí.
 *
 * 0.69.9: una baja que falla (Meta no deja sacar personas de una audiencia muy
 * pequeña, 1870047) ya no frena las altas: se dejan de intentar las bajas en esa
 * vuelta, quien iba a salir sigue guardado y el error queda en la audiencia. Si
 * la plataforma dice que la audiencia ya no existe (`AudiencePlatform::GONE`),
 * se olvida lo enviado y se crea otra vez en la misma vuelta (una sola vez).
 *
 * 0.80.0: la lista vive en la cuenta donde se creó. Si el destino cambió de cuenta, se suelta (queda allá, sin
 * cambios) y se crea en la nueva. Una vez al día se le pregunta a la plataforma cuánta gente reconoció
 * (`ReportsMatchRate`), y si responde que la lista ya no está, también se crea otra vez.
 */
final class SyncAudience
{
    /** Miembros ya enviados que se leen (y descifran) por vuelta al comparar (`igr-audiences.compare_page`). */
    public const PAGE = 1000;

    /** Cada cuánto se pregunta qué parte reconoció la plataforma: una vez al día, aunque se sincronice dos veces. */
    public const MATCH_RATE_HOURS = 20;

    public function __construct(private readonly AudiencePlatforms $platforms, private readonly CurrentWorkspace $current) {}

    /** @return array{added: int, removed: int, members: int, skipped_no_consent: int, error: string|null} */
    public function handle(AudienceSync $sync, ?CarbonImmutable $now = null): array
    {
        return $this->run($sync, $now ?? CarbonImmutable::now(), true);
    }

    /** @return array{added: int, removed: int, members: int, skipped_no_consent: int, error: string|null} */
    private function run(AudienceSync $sync, CarbonImmutable $now, bool $mayRecreate): array
    {
        $workspace = $this->current->get();
        $sync->forceFill(['last_attempt_at' => $now])->save();
        $destination = AdDestination::query()->find($sync->destination_id);
        if ($destination === null || ! $destination->isActive()) {
            return $this->fail($sync, __('El destino de anuncios ya no existe o está en pausa. Actívalo en Anuncios y conversiones → Plataformas.'));
        }
        $platform = $this->platforms->for($destination->platform);
        if (($missing = $platform->missing($destination)) !== null) {
            return $this->fail($sync, $missing);
        }
        if ($sync->inOtherAccount($destination)) {
            Log::info('igr.audiences.account_changed', ['audience' => $sync->id]);
            $this->forget($sync);
        }
        $sync->forceFill(['platform_account' => $destination->adAccount()])->save();
        // TikTok (0.69.7) no crea audiencias vacías: la crea el primer lote de altas, más abajo.
        $withMembers = $platform instanceof CreatesWithMembers ? $platform : null;
        if ($sync->platform_audience_id === null && $withMembers === null) {
            [$result, $audienceId] = $platform->create($destination, $sync);
            if (! $result->isDelivered() || $audienceId === null) {
                return $this->fail($sync, $result->message !== '' ? $result->message : __('La plataforma no creó la audiencia.'), $result);
            }
            // Recién creada no hay a quién reconocer: se pregunta al otro día.
            $sync->forceFill(['platform_audience_id' => $audienceId, 'match_checked_at' => $now])->save();
        }
        $audienceId = $sync->platform_audience_id !== null ? (string) $sync->platform_audience_id : null;

        [$desired, $skipped] = $this->desired($workspace, $sync, $platform);
        $current = AudienceMember::query()->where('audience_sync_id', $sync->id)->count();
        if ($audienceId === null && $withMembers !== null && count($desired) < $withMembers->minimumMembers()) {
            // No es un error de la audiencia: el grupo todavía es chico. Se reintenta en cada vuelta sin llamar a nadie.
            return $this->fail($sync, __(':platform necesita al menos :min personas con correo o teléfono y permiso para crear la audiencia; este grupo tiene :count. Se intentará otra vez en la próxima sincronización.', [
                'platform' => $destination->platform->label(), 'min' => number_format($withMembers->minimumMembers(), 0, ',', '.'), 'count' => number_format(count($desired), 0, ',', '.'),
            ]), new DeliveryResult(DeliveryResult::RETRY, 0, 'min_members', ''), $current, 0, 0, $skipped);
        }

        // Bajas: lo ya enviado se recorre por páginas, sin guardar toda la audiencia en memoria. Quien sigue igual sale
        // de $desired (ni baja ni alta); quien salió o cambió de correo o teléfono va a bajas. Lo que queda en $desired
        // son las altas. Antes se tenían a la vez la audiencia deseada, la enviada y las dos listas de diferencias.
        $batchSize = $platform->batchSize();
        $pageSize = max(1, (int) config('igr-audiences.compare_page', self::PAGE));
        $removed = 0;
        $remove = [];
        // Quien sigue igual pero se subió hace mucho vuelve a subirse (Google, RefreshesMembers): queda en $desired.
        $refreshBefore = $platform instanceof RefreshesMembers && $audienceId !== null ? $now->subDays($platform->refreshDays()) : null;
        $refresh = [];
        $after = '';
        $removeError = null;
        do {
            $page = AudienceMember::query()->where('audience_sync_id', $sync->id)->where('contact_id', '>', $after)
                ->orderBy('contact_id')->limit($pageSize)->get(['contact_id', 'identifiers', 'synced_at']);
            foreach ($page as $member) {
                /** @var AudienceMember $member */
                $contactId = $member->contact_id;
                $after = $contactId;
                $identifiers = (array) $member->identifiers;
                if (isset($desired[$contactId]) && $desired[$contactId] == $identifiers) {
                    if ($refreshBefore !== null && $member->synced_at->lt($refreshBefore)) {
                        $refresh[$contactId] = true;
                    } else {
                        unset($desired[$contactId]);
                    }

                    continue;
                }
                $remove[$contactId] = $identifiers;
            }
            $last = $page->count() < $pageSize;
            while ($remove !== [] && (count($remove) >= $batchSize || $last)) {
                $batch = array_slice($remove, 0, $batchSize, true);
                $remove = array_slice($remove, $batchSize, null, true);
                // Sin audiencia en la plataforma no hay a quién quitar: solo se olvida lo guardado. Después de una baja
                // que falló no se intentan más en esta vuelta.
                $result = $removeError !== null ? $removeError
                    : ($audienceId === null ? DeliveryResult::delivered() : $platform->remove($destination, $audienceId, array_values(array_filter($batch))));
                if ($result->errorCode === AudiencePlatform::GONE && $mayRecreate) {
                    return $this->recreate($sync, $now);
                }
                if (! $result->isDelivered()) {
                    // Quien no pudo salir sigue guardado con sus datos de antes: no se vuelve a subir en esta vuelta.
                    $removeError = $result;
                    $desired = array_diff_key($desired, $batch);

                    continue;
                }
                AudienceMember::query()->where('audience_sync_id', $sync->id)->whereIn('contact_id', array_map('strval', array_keys($batch)))->delete();
                $removed += count($batch);
            }
        } while (! $last);
        $members = $current - $removed;
        $added = 0;
        $refreshed = 0;
        $notice = null;
        $batch = [];
        $keys = array_keys($desired);
        foreach ($keys as $i => $contactId) {
            // Se pasa al lote y se suelta de $desired: la memoria no crece con una copia de las altas.
            $batch[$contactId] = $desired[$contactId];
            unset($desired[$contactId]);
            if (count($batch) < $batchSize && $i < count($keys) - 1) {
                continue;
            }
            if ($audienceId === null && $withMembers !== null) {
                [$result, $created] = $withMembers->createWith($destination, $sync, array_values($batch));
                if ($result->isDelivered() && $created !== null) {
                    $sync->forceFill(['platform_audience_id' => $created])->save();
                    $audienceId = $created;
                }
            } else {
                $result = $platform->add($destination, (string) $audienceId, array_values($batch));
            }
            if ($result->errorCode === AudiencePlatform::GONE && $mayRecreate) {
                return $this->recreate($sync, $now);
            }
            if ($result->isDelivered() && $result->message !== '') {
                $notice = $result->message;
            }
            if (! $result->isDelivered() || $audienceId === null) {
                return $this->fail($sync, $result->message !== '' ? $result->message : __('La plataforma no creó la audiencia.'), $result, $members, $added, $removed, $skipped);
            }
            $again = array_map('strval', array_keys(array_intersect_key($batch, $refresh)));
            $new = array_diff_key($batch, $refresh);
            DB::transaction(function () use ($sync, $new, $again, $now): void {
                foreach (array_chunk($new, 500, true) as $rows) {
                    $insert = [];
                    foreach ($rows as $id => $identifiers) {
                        // Igual que el cast encrypted:array de AudienceMember, en una sola inserción por lote.
                        $insert[] = ['audience_sync_id' => $sync->id, 'contact_id' => (string) $id, 'identifiers' => Crypt::encryptString((string) json_encode($identifiers)), 'synced_at' => $now];
                    }
                    AudienceMember::query()->insert($insert);
                }
                foreach (array_chunk($again, 500) as $ids) {
                    AudienceMember::query()->where('audience_sync_id', $sync->id)->whereIn('contact_id', $ids)->update(['synced_at' => $now]);
                }
            });
            $added += count($new);
            $members += count($new);
            $refreshed += count($again);
            $batch = [];
        }

        if ($removeError !== null) {
            // Las altas sí salieron: la audiencia queda al día salvo las bajas, y el error de las bajas a la vista.
            $sync->forceFill(['last_synced_at' => $now])->save();

            return $this->fail($sync, $removeError->message, $removeError, $members, $added, $removed, $skipped);
        }

        if ($platform instanceof ReportsMatchRate && ($sync->match_checked_at === null || $sync->match_checked_at->lte($now->subHours(self::MATCH_RATE_HOURS)))) {
            $answer = $platform->matchRate($destination, (string) $audienceId);
            // La borraron allá y hoy no había altas ni bajas que lo mostraran.
            if ($answer !== null && ! $answer['found'] && $mayRecreate) {
                return $this->recreate($sync, $now);
            }
            // Sin respuesta se conserva el dato anterior: falla otra cosa, no la lista.
            if ($answer !== null && $answer['found']) {
                $sync->forceFill(['match_rate' => $answer['rate'], 'match_checked_at' => $now]);
            }
        }

        $sync->forceFill([
            'status' => $sync->status === 'paused' ? 'paused' : 'active',
            'members_count' => $members, 'last_added' => $added, 'last_removed' => $removed, 'skipped_no_consent' => $skipped,
            // Un aviso de un lote aceptado (personas que la plataforma no pudo leer) queda a la vista sin marcar error.
            'last_synced_at' => $now, 'last_error' => $notice !== null ? mb_substr($notice, 0, 500) : null,
        ])->save();
        Log::info('igr.audiences.synced', ['audience' => $sync->id, 'added' => $added, 'removed' => $removed, 'refreshed' => $refreshed, 'members' => $members]);

        return ['added' => $added, 'removed' => $removed, 'members' => $members, 'skipped_no_consent' => $skipped, 'error' => null];
    }

    /**
     * La audiencia ya no existe en la plataforma (la borraron allá): se olvida su ID y lo que se le había enviado, y
     * se vuelve a sincronizar en esta misma vuelta, que la crea de nuevo con todo el grupo.
     *
     * @return array{added: int, removed: int, members: int, skipped_no_consent: int, error: string|null}
     */
    private function recreate(AudienceSync $sync, CarbonImmutable $now): array
    {
        Log::warning('igr.audiences.recreated', ['audience' => $sync->id]);
        $this->forget($sync);

        return $this->run($sync, $now, false);
    }

    /** Olvida la lista de la plataforma y a quién se le había enviado. */
    private function forget(AudienceSync $sync): void
    {
        DB::transaction(function () use ($sync): void {
            AudienceMember::query()->where('audience_sync_id', $sync->id)->delete();
            $sync->forceFill(['platform_audience_id' => null, 'platform_account' => null, 'members_count' => 0, 'matched_count' => null, 'match_rate' => null, 'match_checked_at' => null])->save();
        });
    }

    /**
     * Quién debe estar: miembros vivos del segmento que cumplen la regla de
     * consentimiento, con sus identificadores para esta plataforma.
     *
     * @return array{0: array<string, array<string, string>>, 1: int} identificadores por contacto y cuántos quedaron fuera por consentimiento
     */
    private function desired(Workspace $workspace, AudienceSync $sync, AudiencePlatform $platform): array
    {
        $base = DB::table('segment_memberships as m')->join('contacts as c', 'c.id', '=', 'm.contact_id')
            ->where('m.workspace_id', $workspace->id)->where('m.segment_id', $sync->segment_id)
            ->where('c.workspace_id', $workspace->id)->whereNull('c.deleted_at')->whereNull('c.merged_into_id');
        $alive = (clone $base)->count();
        $country = (string) $workspace->setting('default_phone_country', $workspace->country ?: 'CO');

        $desired = [];
        AudienceEligibility::apply(clone $base, $workspace)->select('c.id')
            ->chunkById(1000, function ($rows) use (&$desired, $platform, $country): void {
                $contacts = Contact::query()->whereIn('id', $rows->pluck('id')->all())->get(['id', 'email', 'phone', 'country']);
                foreach ($contacts as $contact) {
                    $identifiers = $platform->identifiers($contact->email, $contact->phone, (string) ($contact->getAttribute('country') ?: $country));
                    if ($identifiers !== []) {
                        ksort($identifiers);
                        $desired[$contact->id] = $identifiers;
                    }
                }
            }, 'c.id', 'id');
        $eligible = AudienceEligibility::apply(clone $base, $workspace)->count();

        return [$desired, max(0, $alive - $eligible)];
    }

    /** @return array{added: int, removed: int, members: int, skipped_no_consent: int, error: string} */
    private function fail(AudienceSync $sync, string $message, ?DeliveryResult $result = null, ?int $members = null, int $added = 0, int $removed = 0, ?int $skipped = null): array
    {
        $retry = $result !== null && $result->status === DeliveryResult::RETRY;
        $sync->forceFill(array_filter([
            // Un error temporal no marca la audiencia como rota: se reintenta en la próxima corrida.
            'status' => $retry || $sync->status === 'paused' ? $sync->status : 'error',
            'last_error' => mb_substr($message !== '' ? $message : __('La plataforma rechazó la sincronización.'), 0, 500),
            'members_count' => $members,
            'last_added' => $added,
            'last_removed' => $removed,
            'skipped_no_consent' => $skipped,
        ], fn ($v) => $v !== null))->save();
        Log::warning('igr.audiences.failed', ['audience' => $sync->id, 'code' => $result?->errorCode]);

        return ['added' => $added, 'removed' => $removed, 'members' => $members ?? $sync->members_count, 'skipped_no_consent' => $skipped ?? $sync->skipped_no_consent, 'error' => $message];
    }
}
