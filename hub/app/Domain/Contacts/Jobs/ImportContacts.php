<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Jobs;

use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Consent\Support\ConsentDeclaration;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Models\ContactImport;
use App\Domain\Contacts\Queries\ProfileQuery;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Contacts\Support\CsvReader;
use App\Domain\Contacts\Support\ImportCountry;
use App\Domain\Contacts\Support\ImportDate;
use App\Domain\Contacts\Support\ImportIssues;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Segments\Actions\ComputeSegmentsQuietly;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Importa contactos de un CSV (modulos.md M03, cumplimiento.md §3.1). Crea o
 * completa contactos por correo o teléfono (nunca pisa datos existentes ni
 * fusiona perfiles) y registra el consentimiento solo si se declaró su
 * origen, cómo se obtuvo y su fecha; sin esa declaración, los contactos solo
 * pueden recibir mensajes transaccionales. Con una columna `consent_<canal>`,
 * el consentimiento de ese canal sale de cada fila (solo «sí»); sin ella, la
 * declaración vale para todas. Nunca se le devuelve a quien revocó o se dio de
 * baja. El archivo se borra al terminar.
 *
 * Desde la 0.78.0 trabaja por tramos: guarda por dónde va después de cada lote y, pasado `$budget`, sigue en otro job, así
 * un archivo grande no se queda a medias. Una fila que falla no detiene a las demás; las que no entraron y las que entraron
 * incompletas se cuentan aparte y quedan en un archivo para corregir (`ImportIssues`).
 */
final class ImportContacts implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    /** Si el proceso se corta (el servidor se reinicia), sigue desde el último lote; un error no se repite: queda fallida (0.84.0). */
    public int $tries = 3;

    public int $maxExceptions = 1;

    private const BATCH = 500;

    /** Cuántas filas de cada clase se listan en la pantalla; todas van en el archivo para corregir. */
    private const LISTED = 50;

    /** Filas seguidas que fallan al guardarse antes de detenerse: ya no es la fila, es la base de datos. */
    private const MAX_FAILURES = 20;

    private int $failures = 0;

    /** @param  int  $budget  segundos que trabaja antes de seguir en otro job */
    public function __construct(public string $workspaceIdValue, public string $importId, public int $budget = 1200)
    {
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
        if ($import->path === null || in_array($import->status, ['completed', 'failed'], true)) {
            return;
        }
        $path = $import->path;
        $workspace = $current->get();
        $started = microtime(true);
        $totals = $import->totals ?? ['rows' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'invalid' => 0, 'incomplete' => 0, 'consents' => 0];
        $errors = $import->errors ?? [];

        try {
            $content = Crypt::decryptString((string) Storage::disk('local')->get($path));
            $csv = CsvReader::read($content);
            $columns = [];
            foreach ($csv['headers'] as $i => $header) {
                $field = $import->mapping[$header] ?? 'ignore';
                if ($field !== 'ignore') {
                    $columns[$i] = $field;
                }
            }
            $fields = ContactField::query()->get()->keyBy('key');
            [$count, $orders] = self::scan($content, $columns, $fields->filter(fn (ContactField $f) => $f->type === 'date')->keys()->map(fn ($k) => 'custom:'.$k)->all());
            unset($content);
            $totals['rows'] = $count;
            $import->forceFill(['status' => 'running', 'totals' => $totals])->save();
            $context = ['workspace' => $workspace, 'import' => $import, 'columns' => $columns, 'orders' => $orders, 'fields' => $fields->all(), 'consents' => $consents];

            $batch = [];
            foreach ($csv['rows'] as $line => $row) {
                if ($line <= $import->cursor) {
                    continue; // ya entró en un tramo anterior
                }
                $batch[$line] = $row;
                if (count($batch) === self::BATCH) {
                    $this->processBatch($context, $csv['headers'], $batch, $totals, $errors);
                    $batch = [];
                    if (microtime(true) - $started >= $this->budget) {
                        self::dispatch($this->workspaceIdValue, $this->importId, $this->budget);

                        return;
                    }
                }
            }
            $this->processBatch($context, $csv['headers'], $batch, $totals, $errors);
            $status = 'completed';
        } catch (Throwable $e) {
            self::log($import, $e);
            $errors = [self::stopped(), ...$errors];
            $status = 'failed';
        }

        $import->forceFill(['status' => $status, 'totals' => $totals, 'errors' => $errors, 'path' => null, 'finished_at' => now()])->save();
        Storage::disk('local')->delete($path);
        $audit->handle('contacts.imported', $import, ['totals' => $totals, 'consent_declared' => $import->consent !== null], $workspace->id, null, $import->getAttribute('user_id'));
        // K8 (0.32.0): los grupos con las personas nuevas, ya y sin disparar automatizaciones.
        if ($status === 'completed' || $totals['created'] + $totals['updated'] > 0) {
            app(ComputeSegmentsQuietly::class)->all($workspace);
        }
    }

    /** Se acabó el tiempo o la memoria a mitad de un lote: la importación no se queda «Importando» ni el archivo guardado. */
    public function failed(?Throwable $e = null): void
    {
        $import = ContactImport::query()->withoutGlobalScopes()->where('workspace_id', $this->workspaceIdValue)->find($this->importId);
        if ($import === null || in_array($import->status, ['completed', 'failed'], true)) {
            return;
        }
        if ($import->path !== null) {
            Storage::disk('local')->delete($import->path);
        }
        $import->forceFill(['status' => 'failed', 'path' => null, 'errors' => [self::stopped(), ...($import->errors ?? [])], 'finished_at' => now()])->save();
    }

    /** @return array{row: int, message: string, kind: string} */
    private static function stopped(): array
    {
        return ['row' => 0, 'message' => __('La importación se detuvo antes de terminar. Lo que alcanzó a entrar quedó guardado: sube otra vez el mismo archivo y no se duplica a nadie.'), 'kind' => 'stopped'];
    }

    /** Solo la clase y el código: el mensaje de la base de datos trae los datos de la fila. */
    private static function log(ContactImport $import, Throwable $e, int $line = 0): void
    {
        Log::warning('contacts.import_failed', ['import' => $import->publicId(), 'row' => $line, 'error' => $e::class, 'code' => (string) $e->getCode()]);
    }

    /**
     * Cuántas filas trae el archivo y en qué orden vienen las fechas de cada columna (`ImportDate::order`).
     *
     * @param  array<int, string>  $columns
     * @param  array<int, string>  $customDates
     * @return array{int, array<string, string>}
     */
    private static function scan(string $content, array $columns, array $customDates): array
    {
        $dates = array_filter($columns, fn (string $field) => in_array($field, ['birthday', 'renewal_at', ...$customDates], true));
        $orders = [];
        foreach ($dates as $i => $field) {
            $orders[$field] = ImportDate::order((function () use ($content, $i): \Generator {
                foreach (CsvReader::read($content)['rows'] as $row) {
                    yield $row[$i] ?? '';
                }
            })());
        }

        return [iterator_count(CsvReader::read($content)['rows']), $orders];
    }

    /**
     * @param  array{workspace: Workspace, import: ContactImport, columns: array<int, string>, orders: array<string, string>, fields: array<string, ContactField>, consents: RecordConsent}  $context
     * @param  list<string>  $headers
     * @param  array<int, list<string>>  $batch
     * @param  array<string, int>  $totals
     * @param  list<array{row: int, message: string, kind?: string}>  $errors
     */
    private function processBatch(array $context, array $headers, array $batch, array &$totals, array &$errors): void
    {
        if ($batch === []) {
            return;
        }
        $import = $context['import'];
        // Los eventos del permiso van juntos al terminar el lote y no disparan automatizaciones (0.84.0).
        $results = $context['consents']->together($context['workspace'], function () use ($context, $batch): array {
            try {
                $results = DB::transaction(function () use ($context, $batch): array {
                    $results = [];
                    foreach ($batch as $line => $row) {
                        $results[$line] = $this->importRow($context, (int) $line, $row);
                    }

                    return $results;
                });
                $this->failures = 0;

                return $results;
            } catch (Throwable) {
                return $this->oneByOne($context, $batch);
            }
        });

        $issues = [];
        foreach ($results as $line => $result) {
            $totals[$result['outcome']]++;
            $totals['consents'] += $result['consents'];
            if ($result['problems'] === []) {
                continue;
            }
            $rejected = $result['outcome'] === 'invalid';
            if (! $rejected) {
                $totals['incomplete'] = ($totals['incomplete'] ?? 0) + 1;
            }
            $message = implode(' ', $result['problems']);
            $issues[] = [...array_pad(array_slice($batch[$line], 0, count($headers)), count($headers), ''), (string) $line, $message];
            if ($totals[$rejected ? 'invalid' : 'incomplete'] <= self::LISTED) {
                $errors[] = ['row' => (int) $line, 'message' => $message, 'kind' => $rejected ? 'rejected' : 'incomplete'];
            }
        }
        $part = $import->issue_parts;
        if ($issues !== []) {
            ImportIssues::store($import, ++$part, $part === 1 ? [ImportIssues::headers($headers), ...$issues] : $issues);
        }
        $import->forceFill(['totals' => $totals, 'errors' => $errors, 'cursor' => array_key_last($batch), 'issue_parts' => $part])->save();
    }

    /**
     * El lote falló: fila por fila, para que una sola (un dato que la base no acepta) no deje fuera a las otras 499.
     *
     * @param  array{workspace: Workspace, import: ContactImport, columns: array<int, string>, orders: array<string, string>, fields: array<string, ContactField>, consents: RecordConsent}  $context
     * @param  array<int, list<string>>  $batch
     * @return array<int, array{outcome: string, consents: int, problems: list<string>}>
     */
    private function oneByOne(array $context, array $batch): array
    {
        $results = [];
        foreach ($batch as $line => $row) {
            try {
                $results[$line] = DB::transaction(fn (): array => $this->importRow($context, (int) $line, $row));
                $this->failures = 0;
            } catch (Throwable $e) {
                if (++$this->failures >= self::MAX_FAILURES) {
                    throw $e;
                }
                self::log($context['import'], $e, (int) $line);
                $results[$line] = ['outcome' => 'invalid', 'consents' => 0, 'problems' => [__('No pudimos guardar esta fila: revisa que sus datos estén en la columna correcta.')]];
            }
        }

        return $results;
    }

    /**
     * @param  array{workspace: Workspace, import: ContactImport, columns: array<int, string>, orders: array<string, string>, fields: array<string, ContactField>, consents: RecordConsent}  $context
     * @param  list<string>  $row
     * @return array{outcome: string, consents: int, problems: list<string>}
     */
    private function importRow(array $context, int $line, array $row): array
    {
        ['workspace' => $workspace, 'import' => $import, 'orders' => $orders] = $context;
        $consent = $import->consent;
        $problems = [];
        $data = [];
        foreach ($context['columns'] as $i => $field) {
            $value = $row[$i] ?? '';
            // Varias columnas de etiquetas se suman (el asistente lo permite).
            $data[$field] = $field === 'tags' && ($data['tags'] ?? '') !== '' ? $data['tags'].','.$value : $value;
        }
        $email = filter_var($data['email'] ?? '', FILTER_VALIDATE_EMAIL) ? BlindIndex::normalizeEmail((string) $data['email']) : null;
        $country = ImportCountry::code($data['country'] ?? '');
        $business = (string) ($workspace->setting('default_phone_country', $workspace->country) ?? 'CO');
        $phone = Phone::toE164($data['phone'] ?? null, $country ?? $business);
        if ($email === null && $phone === null) {
            return ['outcome' => 'invalid', 'consents' => 0, 'problems' => [__('Sin correo ni teléfono válido.')]];
        }
        // El dato inválido no se guarda, pero se avisa: la fila entra solo con lo que sí sirve.
        if ($email === null && trim($data['email'] ?? '') !== '') {
            $problems[] = __('Correo inválido: no se guardó y el contacto se importó solo con el teléfono.');
        }
        if ($phone === null && trim($data['phone'] ?? '') !== '') {
            $problems[] = __('Teléfono inválido: no se guardó y el contacto se importó solo con el correo.');
        }
        if ($country === null && trim($data['country'] ?? '') !== '') {
            $problems[] = $phone !== null && ! str_starts_with(trim((string) $data['phone']), '+')
                ? __('No reconocimos el país: el teléfono se leyó como de :country.', ['country' => ImportCountry::name($business)])
                : __('No reconocimos el país y no se guardó.');
        }

        $emailBidx = $email !== null ? BlindIndex::email($workspace->id, $email) : null;
        $phoneBidx = $phone !== null ? BlindIndex::phone($workspace->id, $phone) : null;
        $owners = self::owners(array_values(array_filter([$emailBidx, $phoneBidx])));
        $contactId = $owners[(string) $emailBidx] ?? $owners[(string) $phoneBidx] ?? null;
        $contact = $contactId !== null ? Contact::query()->find($contactId) : null;
        $isNew = $contact === null;
        if ($isNew) {
            $contact = new Contact(['workspace_id' => $workspace->id, 'lifecycle_stage' => $consent !== null ? 'subscriber' : 'lead', 'first_seen_at' => now(), 'last_seen_at' => now()]);
            $contact->setAttribute('id', $contact->newUniqueId());
        }
        /** @var Contact $contact */
        $changed = false;
        $empty = fn (string $field): bool => in_array($contact->getAttribute($field), [null, ''], true);
        $fill = function (string $field, ?string $value) use ($contact, $empty, &$changed): void {
            if ($value !== null && $value !== '' && $empty($field)) {
                $contact->setAttribute($field, $value);
                $changed = true;
            }
        };
        foreach (['email' => [$email, $emailBidx], 'phone' => [$phone, $phoneBidx]] as $field => [$value, $bidx]) {
            if ($value === null) {
                continue;
            }
            if (($owners[(string) $bidx] ?? $contact->id) !== $contact->id) {
                $problems[] = $field === 'email' ? __('Ese correo ya es de otra persona: aquí no se guardó.') : __('Ese teléfono ya es de otra persona: aquí no se guardó.');
            } elseif ($empty($field)) {
                $fill($field, $value);
                $contact->setAttribute($field.'_bidx', $bidx);
            } elseif ($contact->getAttribute($field.'_bidx') !== $bidx) {
                $problems[] = $field === 'email' ? __('Ya tenía otro correo: se dejó el que estaba.') : __('Ya tenía otro teléfono: se dejó el que estaba.');
            }
        }
        // El nombre de la importación reemplaza al provisional del perfil de WhatsApp (0.36.3).
        if (ContactName::replaceProvisional($contact, $data['first_name'] ?? null, $data['last_name'] ?? null)) {
            $changed = true;
        }
        foreach (['first_name' => 120, 'last_name' => 120, 'city' => 120, 'region_code' => 16] as $field => $max) {
            $fill($field, isset($data[$field]) ? mb_substr($data[$field], 0, $max) : null);
        }
        $fill('country', $country);
        foreach (['birthday' => __('No entendimos el cumpleaños: escríbelo como día/mes/año, por ejemplo 05/03/1990.'),
            'renewal_at' => __('No entendimos la fecha de renovación: escríbela como día/mes/año, por ejemplo 05/03/2027.')] as $field => $unread) {
            if (trim($data[$field] ?? '') === '' || ! $empty($field)) {
                continue;
            }
            $date = ImportDate::parse($data[$field], $orders[$field] ?? ImportDate::DAY_FIRST, $field === 'birthday');
            $date !== null ? $fill($field, $date) : $problems[] = $unread;
        }
        $tags = array_values(array_filter(array_map('trim', explode(',', $data['tags'] ?? ''))));
        $before = (array) ($contact->getAttribute('tags') ?? []);
        if (array_diff($tags, $before) !== []) {
            $contact->setAttribute('tags', array_values(array_unique(array_merge($before, $tags))));
            $changed = true;
        }
        $custom = (array) ($contact->getAttribute('custom_attributes') ?? []);
        foreach ($data as $field => $value) {
            $key = str_starts_with($field, 'custom:') ? substr($field, 7) : '';
            if ($key === '' || trim($value) === '' || isset($custom[$key])) {
                continue;
            }
            // Los campos propios pasan por la misma revisión que en el perfil; un atributo suelto, sin tipo, va como texto.
            $definition = $context['fields'][$key] ?? null;
            $result = $definition === null ? ['ok' => true, 'value' => mb_substr($value, 0, 500)]
                : ContactFieldValues::normalize($definition, $definition->type === 'date' ? (ImportDate::parse($value, $orders[$field] ?? ImportDate::DAY_FIRST) ?? $value) : $value);
            if (! $result['ok']) {
                $problems[] = __('«:field» no se guardó. :error', ['field' => $definition->label ?? $key, 'error' => $result['error']]);

                continue;
            }
            $custom[$key] = $result['value'];
            $changed = true;
        }
        $contact->setAttribute('custom_attributes', $custom === [] ? null : $custom);
        if ($contact->first_name !== null && ($contact->isDirty('first_name') || $contact->isDirty('last_name'))) {
            $contact->setAttribute('name_prefix_bidx', IdentityResolver::namePrefixes($workspace->id, $contact->first_name.' '.($contact->last_name ?? '')));
        }
        if (! $isNew && ! $changed && $consent === null) {
            return ['outcome' => 'skipped', 'consents' => 0, 'problems' => $problems];
        }
        $contact->save();
        foreach (['email_hash' => $emailBidx, 'phone_hash' => $phoneBidx] as $type => $value) {
            if ($value !== null && ! isset($owners[$value])) {
                ContactIdentity::query()->create(['workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'type' => $type, 'value' => $value, 'first_seen_at' => now(), 'last_seen_at' => now()]);
            }
        }

        $granted = 0;
        if ($consent !== null) {
            $blocked = ConsentDeclaration::blockedChannels($workspace->id, $isNew ? null : $contact->id, $emailBidx, $phoneBidx);
            foreach ($consent['channels'] as $channel) {
                // Solo si el dato de la fila es el que quedó en la persona: lo que se declaró es para ese correo o ese número.
                $reachable = $channel === 'email' ? $email !== null && $contact->email_bidx === $emailBidx : $phone !== null && $contact->phone_bidx === $phoneBidx;
                // Columna por fila: solo «sí» cuenta; un vacío o un «no» no es consentimiento.
                $accepted = ! array_key_exists('consent_'.$channel, $data) || self::accepted($data['consent_'.$channel]);
                if ($reachable && $accepted && ! in_array($channel, $blocked, true) && $context['consents']->handle($workspace, $contact->id, $channel, 'marketing', 'granted', 'import', null, CarbonImmutable::parse($consent['date'])->startOfDay(), [
                    'import_id' => $import->publicId(), 'declared_source' => $consent['source'], 'legal_basis' => $consent['legal_basis'] ?? null,
                    'filename' => $import->filename, 'row' => $line,
                ])) {
                    $granted++;
                }
            }
        }

        return ['outcome' => $isNew ? 'created' : 'updated', 'consents' => $granted, 'problems' => $problems];
    }

    /**
     * De quién es cada correo o teléfono (por sus identidades y, si faltan, por el índice del contacto), siguiendo las uniones.
     *
     * @param  list<string>  $values
     * @return array<string, string>
     */
    private static function owners(array $values): array
    {
        $owners = ContactIdentity::query()->whereIn('value', $values)->pluck('contact_id', 'value')->map(fn ($id) => (string) $id)->all();
        $missing = array_values(array_diff($values, array_keys($owners)));
        foreach (['email_bidx', 'phone_bidx'] as $column) {
            $owners += $missing === [] ? [] : Contact::query()->whereIn($column, $missing)->whereNull('merged_into_id')->pluck('id', $column)->map(fn ($id) => (string) $id)->all();
        }

        return array_map(function (string $id): string {
            $contact = Contact::query()->find($id);

            return $contact !== null ? (ProfileQuery::survivor($contact)->id ?? $id) : $id;
        }, $owners);
    }

    /** «Sí» en una columna de consentimiento (sí, si, yes, x, 1, true, acepto…). */
    public static function accepted(?string $value): bool
    {
        $v = mb_strtolower(trim((string) $value));
        $v = strtr($v, ['í' => 'i']);

        return in_array($v, ['si', 's', 'yes', 'y', 'x', '1', 'true', 'verdadero', 'acepto', 'acepta', 'aceptado'], true);
    }
}
