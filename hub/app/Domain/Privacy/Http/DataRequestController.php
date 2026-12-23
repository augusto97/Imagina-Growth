<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Http;

use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Queries\ProfileQuery;
use App\Domain\Privacy\Actions\CreateDataRequest;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Privacy\Jobs\EraseActivity;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Privacy\Support\ContactDataPdf;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Solicitudes de los titulares desde el panel (cumplimiento.md §9). */
final class DataRequestController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET /api/w/{workspace}/data-requests */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.exportContacts');

        return response()->json([
            'data' => DataRequest::query()->orderByDesc('created_at')->limit(200)->get()->map(fn (DataRequest $r) => $this->present($r)),
            // El formulario del negocio para compartir en su política de datos (0.78.0).
            'form_url' => url('legal/datos/'.$this->current->get()->publicId()),
        ]);
    }

    /** POST /api/w/{workspace}/contacts/{contact}/data-requests {kind: access|delete} */
    public function store(Request $request, string $contact, CreateDataRequest $create): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:access,delete']]);
        Gate::authorize($data['kind'] === 'delete' ? 'ws.deleteContacts' : 'ws.exportContacts');
        $model = Contact::findByPublicId($contact) ?? abort(404);
        /** @var User $user */
        $user = $request->user();
        $dataRequest = $create->handle($this->current->get(), $model->id, $data['kind'], null, 'panel', $user->id);

        return response()->json($this->present($dataRequest), 201);
    }

    /** POST /api/w/{workspace}/data-requests/{request}/execute — exporta o borra. */
    public function execute(Request $request, string $dataRequest, ExportContactData $export, DeleteContactData $delete, RecordAuditLog $audit): JsonResponse
    {
        $model = DataRequest::findByPublicId($dataRequest) ?? abort(404);
        Gate::authorize($model->kind === 'delete' ? 'ws.deleteContacts' : 'ws.exportContacts');
        if ($model->status === DataRequest::COMPLETED) {
            throw ValidationException::withMessages(['request' => __('La solicitud ya se completó.')]);
        }
        // Ya se borró de la base y falta su actividad del sitio (0.84.0): no se da por atendida «sin datos», se sigue.
        if ($model->status === DataRequest::ERASING) {
            EraseActivity::dispatch($model->workspace_id, $model->id);

            return response()->json($this->present($model->refresh()));
        }
        $contact = $model->contact_id !== null ? Contact::query()->whereKey($model->contact_id)->first() : null;
        // Pidió antes de estar en la base, o su perfil se unió a otro después: se busca otra vez por lo que escribió (0.78.0).
        $contact = $contact !== null ? (ProfileQuery::survivor($contact) ?? $contact)
            : Contact::query()->whereKey(CreateDataRequest::contactFor($this->current->get(), $model->requester) ?? '')->first();
        if ($contact === null) {
            // `checked_at`: no quedó nada a medias (0.84.0), así que `igr:privacy:finish` no tiene que buscarlo.
            $model->forceFill(['status' => DataRequest::COMPLETED, 'completed_at' => now(), 'evidence' => ($model->evidence ?? []) + ['result' => 'sin datos de esa persona', 'checked_at' => now()->toIso8601String()]])->save();

            return response()->json($this->present($model));
        }
        /** @var User $user */
        $user = $request->user();
        $workspace = $this->current->get();

        if ($model->kind === 'delete') {
            $request->validate(['confirm' => ['required', 'in:BORRAR']]);
            $delete->handle($workspace, $contact, $user->id, $model);
            $model->refresh();
        } else {
            $payload = $export->handle($workspace, $contact);
            $path = "exports/{$workspace->id}/{$model->id}.json.enc";
            Storage::disk('local')->put($path, Crypt::encryptString((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)));
            $model->forceFill(['status' => DataRequest::COMPLETED, 'completed_at' => now(), 'evidence' => ($model->evidence ?? []) + ['export' => $path, 'events' => count($payload['events'])]])->save();
            $audit->handle('contact.exported', $contact, ['request' => $model->publicId()], $workspace->id, null, $user->id);
        }

        return response()->json($this->present($model));
    }

    /** GET /api/w/{workspace}/data-requests/{request}/download?formato=pdf — el archivo técnico (JSON) o el que la persona puede leer (PDF, 0.78.0) */
    public function download(Request $request, string $dataRequest, RecordAuditLog $audit, ContactDataPdf $pdf): Response
    {
        Gate::authorize('ws.exportContacts');
        $model = DataRequest::findByPublicId($dataRequest) ?? abort(404);
        $path = $model->evidence['export'] ?? null;
        if ($model->kind !== 'access' || ! is_string($path) || ! Storage::disk('local')->exists($path)) {
            abort(404);
        }
        $readable = $request->query('formato') === 'pdf';
        $audit->handle('data_request.downloaded', $model, ['format' => $readable ? 'pdf' : 'json'], $model->workspace_id);
        $json = Crypt::decryptString((string) Storage::disk('local')->get($path));
        if ($readable) {
            return response($pdf->bytes($this->current->get(), (array) json_decode($json, true)), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="datos-'.$model->publicId().'.pdf"',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="datos-'.$model->publicId().'.json"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Tapado para quien no ve esos datos y, borrada la persona, para todos: queda solo como constancia. */
    private static function requester(DataRequest $r): ?string
    {
        $value = $r->requester;
        if ($value === null || $value === '') {
            return null;
        }
        if (ContactAccess::canSeePii() && ! ($r->kind === 'delete' && $r->status !== DataRequest::PENDING)) {
            return $value;
        }

        return str_contains($value, '@') ? Pii::maskEmail($value) : Pii::maskPhone($value);
    }

    /** @return array<string, mixed> */
    private function present(DataRequest $r): array
    {
        return [
            'id' => $r->publicId(),
            'kind' => $r->kind,
            'status' => $r->status,
            'contact_id' => $r->contact_id ? 'ct_'.$r->contact_id : null,
            'origin' => $r->evidence['origin'] ?? null,
            // Quién la pidió: el correo o el teléfono que escribió, tapado para quien no ve esos datos (0.78.0).
            'requester' => self::requester($r),
            'due_at' => $r->due_at?->toIso8601String(),
            'completed_at' => $r->completed_at?->toIso8601String(),
            'created_at' => $r->getAttribute('created_at')?->toIso8601String(),
            // Los números, cuando terminó: a medio borrar dirían menos de lo que hay.
            'result' => $r->status === DataRequest::ERASING ? [] : array_intersect_key($r->evidence ?? [], array_flip(['deleted', 'events', 'result'])),
            'downloadable' => $r->kind === 'access' && $r->status === DataRequest::COMPLETED && isset($r->evidence['export']),
        ];
    }
}
