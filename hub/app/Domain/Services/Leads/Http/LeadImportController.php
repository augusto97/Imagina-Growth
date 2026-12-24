<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Contacts\Support\ImportCountry;
use App\Domain\Services\Leads\Import\ChangeChoices;
use App\Domain\Services\Leads\Import\CheckLeads;
use App\Domain\Services\Leads\Import\Choices;
use App\Domain\Services\Leads\Import\Currencies;
use App\Domain\Services\Leads\Import\Fields;
use App\Domain\Services\Leads\Import\Files\StoredRows;
use App\Domain\Services\Leads\Import\Files\UnreadableFile;
use App\Domain\Services\Leads\Import\Files\Uploads;
use App\Domain\Services\Leads\Import\Gaps;
use App\Domain\Services\Leads\Import\IssueFile;
use App\Domain\Services\Leads\Import\Jobs\BringLeads;
use App\Domain\Services\Leads\Import\Jobs\ReviewImport;
use App\Domain\Services\Leads\Import\Jobs\UndoImport;
use App\Domain\Services\Leads\Import\Moments;
use App\Domain\Services\Leads\Import\PrepareImport;
use App\Domain\Services\Leads\Import\SheetFacts;
use App\Domain\Services\Leads\Import\Stalled;
use App\Domain\Services\Leads\Import\UndoLeads;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Csv;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * «Traer mi embudo» (0.92.0, docs/diseno/venta-en-el-chat.md §8): subir el archivo de otro programa, decir qué es cada cosa, ver cómo queda,
 * traerlo y, si no quedó bien, deshacerlo. Lo hace quien administra el embudo.
 */
final class LeadImportController
{
    /** Lo que se lee en la petición; más grande, lo lee la cola y la pantalla espera. Un Excel o un ZIP pesan mucho menos que lo que traen. */
    public const READ_NOW = 6 * 1024 * 1024;

    public const READ_NOW_ZIPPED = 2 * 1024 * 1024;

    /** Filas que se revisan en la petición. */
    public const CHECK_NOW = 3000;

    /** Los dos archivos de una vez caben en lo que recibe el servidor (21 MB). */
    private const MAX_KB = 20480;

    public function __construct(private readonly CurrentWorkspace $current, private readonly PrepareImport $prepare, private readonly LeadImportPresenter $presenter) {}

    /** GET leads/imports — lo que ya se trajo y lo que quedó sin terminar. */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $imports = LeadImport::query()->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get()->map(Stalled::release(...));
        $users = User::query()->whereIn('id', $imports->pluck('user_id')->filter()->unique()->all())->get()->keyBy('id');

        return response()->json(['data' => $imports->map(fn (LeadImport $i) => LeadImportPresenter::summary($i, $users[$i->user_id] ?? null))->all()]);
    }

    /** POST leads/imports (multipart: source, file, people_file?) */
    public function store(Request $request): JsonResponse
    {
        $this->allowed();
        $data = $request->validate(['source' => ['required', Rule::in(LeadImport::SOURCES)], 'file' => ['required', 'file', 'max:'.self::MAX_KB], 'people_file' => ['nullable', 'file', 'max:'.self::MAX_KB]]);
        $files = array_filter(['deals' => $this->file($request, 'file'), 'people' => $this->file($request, 'people_file')]);
        if (! isset($files['deals'])) {
            throw ValidationException::withMessages(['file' => (new UnreadableFile('type'))->text()]);
        }
        $import = LeadImport::query()->create([
            'workspace_id' => $this->current->id(), 'user_id' => auth()->id(), 'source' => $data['source'], 'status' => 'reading', 'filename' => self::name($files['deals']),
            'people_filename' => isset($files['people']) ? self::name($files['people']) : null, 'file_hash' => (string) hash_file('sha256', $files['deals']->getPathname()),
        ]);
        try {
            $this->read($import, $files, fn () => $this->prepare->read($import, array_values(array_map(fn (UploadedFile $f) => ['path' => $f->getPathname(), 'name' => self::name($f)], $files)), $this->current->get()));
        } catch (Throwable $e) {
            // Nada a medio leer en la lista, también si lo que falló fue otra cosa.
            $import->delete();
            rescue(fn () => StoredRows::forget($import, everything: true));
            throw self::refused($e);
        }

        return $this->reply($import, 201);
    }

    /** POST leads/imports/{import}/people — el archivo de los contactos, si el de los negocios no trae el teléfono ni el correo. */
    public function people(Request $request, string $import): JsonResponse
    {
        $this->allowed();
        $request->validate(['file' => ['required', 'file', 'max:'.self::MAX_KB]]);
        $file = $this->file($request, 'file') ?? throw ValidationException::withMessages(['file' => (new UnreadableFile('type'))->text()]);
        $model = $this->open($import);
        $before = $model->people_filename;
        $model->forceFill(['people_filename' => self::name($file), 'status' => 'reading']);
        try {
            $this->read($model, ['people' => $file], fn () => $this->prepare->addPeople($model, ['path' => $file->getPathname(), 'name' => self::name($file)], $this->current->get()));
        } catch (Throwable $e) {
            $model->refresh()->forceFill(['people_filename' => $before, 'status' => 'draft'])->save();
            throw self::refused($e);
        }

        return $this->reply($model);
    }

    /** GET leads/imports/{import} */
    public function show(string $import): JsonResponse
    {
        Gate::authorize('ws.manageServices');

        return $this->reply($this->find($import));
    }

    /** PATCH leads/imports/{import} — qué es cada columna y con qué va cada etapa, responsable, estado y motivo. */
    public function update(Request $request, string $import, ChangeChoices $change): JsonResponse
    {
        $this->allowed();
        $model = $this->open($import);
        $choices = Choices::from($model->choices);
        $deals = SheetFacts::from($model->facts['deals'] ?? null);
        if ($choices === null || $deals === null) {
            abort(409);
        }
        $pair = ['array:name,to'];
        $data = $request->validate([
            'columns' => ['sometimes', 'array', 'size:'.count($deals->columns)], 'columns.*' => ['required', Rule::in(Fields::for('deals'))],
            'people' => ['sometimes', 'array', 'size:'.count($choices->people)], 'people.*' => ['required', Rule::in(Fields::for('people'))],
            'order' => ['sometimes', Rule::in([Moments::DAY_FIRST, Moments::MONTH_FIRST])],
            'currency' => ['sometimes', 'string', function (string $_, mixed $value, \Closure $fail): void {
                if ($value !== $this->current->get()->currency && (! is_string($value) || Currencies::code($value) !== $value)) {
                    $fail(__('Esa moneda no la conocemos.'));
                }
            }],
            'country' => ['sometimes', 'string', function (string $_, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ImportCountry::code($value) !== $value) {
                    $fail(__('Ese país no lo conocemos.'));
                }
            }],
            'existing' => ['sometimes', Rule::in([Choices::COMPLETE, Choices::KEEP])],
            'pipelines' => ['sometimes', 'array', 'max:60'], 'pipelines.*' => $pair, 'pipelines.*.name' => ['present', 'nullable', 'string', 'max:120'], 'pipelines.*.to' => ['required', 'string', 'max:40'],
            'stages' => ['sometimes', 'array', 'max:60'], 'stages.*' => ['array:pipeline,name,to'], 'stages.*.pipeline' => ['present', 'nullable', 'string', 'max:120'],
            'stages.*.name' => ['present', 'nullable', 'string', 'max:120'], 'stages.*.to' => ['required', 'string', 'max:32'],
            'statuses' => ['sometimes', 'array', 'max:200'], 'statuses.*' => $pair, 'statuses.*.name' => ['required', 'string', 'max:120'], 'statuses.*.to' => ['required', Rule::in(['open', 'won', 'lost', Choices::SKIP])],
            'owners' => ['sometimes', 'array', 'max:200'], 'owners.*' => $pair, 'owners.*.name' => ['required', 'string', 'max:120'], 'owners.*.to' => ['present', 'nullable', 'string', 'max:40'],
            'reasons' => ['sometimes', 'array', 'max:200'], 'reasons.*' => $pair, 'reasons.*.name' => ['required', 'string', 'max:300'], 'reasons.*.to' => ['present', 'nullable', 'string', 'max:120'],
        ]);
        foreach (['columns', 'people', 'pipelines', 'stages', 'statuses', 'owners', 'reasons'] as $list) {
            if (isset($data[$list])) {
                $data[$list] = array_values($data[$list]);
            }
        }
        $change->handle($model, $data, $this->current->get());

        return $this->reply($model);
    }

    /** POST leads/imports/{import}/check — cómo queda, sin guardar nada del embudo. */
    public function check(string $import, CheckLeads $check): JsonResponse
    {
        $this->allowed();
        $model = $this->open($import);
        $gaps = Gaps::of($model, $this->current->get());
        if ($gaps !== []) {
            throw ValidationException::withMessages(array_column($gaps, 'message', 'what'));
        }
        if ((SheetFacts::from($model->facts['deals'] ?? null)->rows ?? 0) <= self::CHECK_NOW) {
            $check->handle($model, $this->current->get());

            return $this->reply($model);
        }
        $model->forceFill(['status' => 'checking', 'preview' => null])->save();
        ReviewImport::dispatch($model->workspace_id, $model->id);

        return $this->reply($model->refresh(), 202);
    }

    /** POST leads/imports/{import}/start — la trae. Una que se quedó a medias sigue desde donde iba. */
    public function start(string $import): JsonResponse
    {
        $this->allowed();
        $model = $this->find($import);
        $this->turn($model, fn (LeadImport $i) => $i->status === 'ready' || LeadImportPresenter::summary($i, null)['can_resume'], ['status' => 'queued'] + ($model->started_at === null ? ['errors' => null] : []), __('Primero mira cómo queda.'));
        BringLeads::dispatch($model->workspace_id, $model->id);

        return $this->reply($model->refresh(), 202);
    }

    /** POST leads/imports/{import}/undo — quita lo que trajo y nadie tocó. */
    public function undo(string $import): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $this->find($import);
        $this->turn($model, fn (LeadImport $i) => $i->undoable(), ['status' => 'undoing', 'settled_at' => null, 'undo' => $model->undo ?? UndoLeads::START], __('Ya pasaron los :days días para deshacerlo, o no trajo nada.', ['days' => LeadImport::DAYS]));
        UndoImport::dispatch($model->workspace_id, $model->id, (string) auth()->id());

        return $this->reply($model->refresh(), 202);
    }

    /** GET leads/imports/{import}/issues — CSV con las filas que no entraron o entraron distinto, tal como venían, y qué pasó en cada una. */
    public function issues(string $import, RecordAuditLog $audit): StreamedResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $this->find($import);
        abort_unless(LeadImportPresenter::canDownload($model), 403);
        $sheet = SheetFacts::from($model->facts['deals'] ?? null);
        abort_unless($sheet !== null && IssueFile::available($model), 404);
        $audit->handle('leads.import_issues_downloaded', $model, [], $model->workspace_id);

        return response()->streamDownload(function () use ($model, $sheet): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            foreach (IssueFile::rows($model, $sheet->headers()) as $row) {
                fputcsv($out, Csv::row($row), ',', '"', '');
            }
            fclose($out);
        }, 'filas-para-revisar.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** DELETE leads/imports/{import} — la descarta con su archivo; una que ya trajo algo no se borra, se deshace. */
    public function destroy(string $import): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $this->find($import);
        if (! LeadImportPresenter::discardable($model)) {
            return self::conflict('import_busy', __('Esta importación ya trajo ventas o se está leyendo: no se puede descartar.'));
        }
        StoredRows::forget($model, everything: true);
        $model->delete();

        return response()->json(null, 204);
    }

    /** Quien administra el embudo, con la cuenta al día. */
    private function allowed(): void
    {
        Gate::authorize('ws.manageServices');
        if (! app(Entitlements::class)->allows($this->current->get(), 'imports')) {
            throw new HttpResponseException(response()->json(['error' => 'billing_suspended', 'message' => __('La cuenta está suspendida por facturación: las importaciones se reanudan al regularizarla.')], 402));
        }
    }

    private function find(string $import): LeadImport
    {
        return Stalled::release(LeadImport::findByPublicId($import) ?? abort(404));
    }

    /** Una que todavía se puede cambiar. */
    private function open(string $import): LeadImport
    {
        $model = $this->find($import);
        if (! in_array($model->status, LeadImport::OPEN, true)) {
            throw new HttpResponseException(self::conflict('import_closed', __('Esta importación ya no se puede cambiar. Vuelve a cargar la página para ver en qué va.')));
        }

        return $model;
    }

    /**
     * Una a la vez en cada negocio: dos trayendo a las mismas personas se pisarían.
     *
     * @param  \Closure(LeadImport): bool  $ready
     * @param  array<string, mixed>  $set
     */
    private function turn(LeadImport $import, \Closure $ready, array $set, string $why): void
    {
        Cache::lock(RedisKey::for($import->workspace_id, 'leads:import'), 15)->block(5, function () use ($import, $ready, $set, $why): void {
            $busy = LeadImport::query()->whereIn('status', LeadImport::BUSY)->get()->map(Stalled::release(...))->first(fn (LeadImport $i) => in_array($i->status, LeadImport::BUSY, true));
            if ($busy !== null) {
                throw new HttpResponseException(self::conflict('import_running', $busy->id === $import->id ? __('Ya se está haciendo. En un momento ves cómo quedó.')
                    : __('Hay otro embudo entrando («:name»). Cuando termine puedes seguir con este.', ['name' => $busy->filename])));
            }
            $import->refresh();
            if (! $ready($import)) {
                throw new HttpResponseException(self::conflict('import_not_ready', $why));
            }
            $import->forceFill($set)->save();
        });
    }

    /** Lo que tiene el archivo se dice en palabras; lo demás es un error de aquí. */
    private static function refused(Throwable $e): Throwable
    {
        return $e instanceof UnreadableFile ? ValidationException::withMessages(['file' => $e->text()]) : $e;
    }

    private static function conflict(string $error, string $message): JsonResponse
    {
        return response()->json(['error' => $error, 'message' => $message], 409);
    }

    private function reply(LeadImport $import, int $status = 200): JsonResponse
    {
        return response()->json($this->presenter->detail($import, $this->current->get(), $import->user_id !== null ? User::query()->find($import->user_id) : null), $status);
    }

    private function file(Request $request, string $key): ?UploadedFile
    {
        $file = $request->file($key);

        return $file instanceof UploadedFile && $file->isValid() ? $file : null;
    }

    private static function name(UploadedFile $file): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', mb_scrub($file->getClientOriginalName(), 'UTF-8'))), 0, 255);
    }

    /**
     * Lo lee ya o lo deja para la cola, según lo que pesa.
     *
     * @param  array<'deals'|'people', UploadedFile>  $files
     * @param  \Closure(): void  $now
     *
     * @throws UnreadableFile
     */
    private function read(LeadImport $import, array $files, \Closure $now): void
    {
        $weight = 0.0;
        foreach ($files as $file) {
            $zipped = file_get_contents($file->getPathname(), false, null, 0, 2) === 'PK';
            $weight += (int) $file->getSize() / ($zipped ? self::READ_NOW_ZIPPED : self::READ_NOW);
        }
        if ($weight <= 1) {
            $now();

            return;
        }
        foreach ($files as $kind => $file) {
            Uploads::keep($import, $kind, $file);
        }
        $import->save();
        ReviewImport::dispatch($import->workspace_id, $import->id);
        $import->refresh();
    }
}
