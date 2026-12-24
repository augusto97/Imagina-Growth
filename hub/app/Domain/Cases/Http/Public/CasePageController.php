<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Public;

use App\Domain\Bookings\Http\Public\BookingContactForm;
use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Cases\Support\CaseFiles;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Cases\Support\CaseLimits;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CaseUploads;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\FormStamp;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * La página de un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §4): `/p/{clave}/caso/{clave del caso}`. Quien tiene el enlace lo ve y puede
 * agregar algo, decir que no quedó resuelto (siete días), calificarlo o, cuando ya pasaron, abrir otro que dice de cuál viene. Sin cuenta, sin
 * sesión y sin JavaScript también.
 *
 * El enlace es la prueba: por eso aquí no hay trampa ni reloj contra robots, solo topes. **Repetir un paso** (dos toques, volver atrás) con lo
 * mismo escrito no hace nada la segunda vez.
 *
 * @phpstan-import-type Upload from CaseUploads
 */
final class CasePageController
{
    /** Cada cosa que puede hacer, y con qué vuelve a la página. */
    public const ACTIONS = ['agregar' => 'agregado', 'reabrir' => 'abierto', 'calificar' => 'calificado', 'otro' => 'nuevo'];

    public const MAX_TEXT = 5000;

    public function __construct(private readonly PublicCases $public, private readonly CasePage $page, private readonly CaseDesk $desk) {}

    /** GET p/{publicKey}/caso/{token}[?nuevo=1|hecho=agregado] */
    public function show(Request $request, string $publicKey, string $token): Response
    {
        return $this->with($request, $publicKey, $token, 'case', 90, fn (Workspace $workspace, SupportCase $case): Response => $this->render($workspace, $case, $publicKey, [
            'fresh' => $request->query('nuevo') === '1', 'done' => in_array($request->query('hecho'), self::ACTIONS, true) ? $request->query('hecho') : null, 'locked' => $request->query('pdf') === '1',
        ]));
    }

    /** POST p/{publicKey}/caso/{token}/{action} {body?, rating?, files[]?, photos[]?, t} */
    public function act(Request $request, string $publicKey, string $token, string $action): Response
    {
        return $this->with($request, $publicKey, $token, 'case-act', 20, function (Workspace $workspace, SupportCase $case) use ($request, $publicKey, $action): Response {
            $body = BookingContactForm::clean($request->input('body'));
            $again = fn (?string $error, array $uploads = [], int $status = 422): Response => $this->again($request, $workspace, $case, $publicKey, $action, $body, $error, $uploads, $status);
            if (! CaseLimits::allow('act:'.$case->id, CaseLimits::max('actions_per_case_per_day'))) {
                return $again((string) __('Hoy ya agregaste muchas cosas a este caso. Vuelve a intentarlo mañana.'), status: 429);
            }
            $clientId = 'p'.substr(hash('sha256', implode('|', [$case->id, $action, (string) $request->string('t'), (string) $body])), 0, 40);
            $made = $this->made($case, $action, $clientId);
            if ($made !== null) {
                return $this->back($request, $publicKey, $made, $action);
            }
            if ($action === 'calificar') {
                return $this->done($request, $publicKey, $case, $action, $again, [], fn (): SupportCase => $this->desk->rate($case, $request->integer('rating')));
            }
            ['uploads' => $uploads, 'error' => $fileError] = CaseFilesField::take($request, $workspace, self::scope($case));
            if ($fileError !== null) {
                return $again($fileError, $uploads);
            }
            if (mb_strlen((string) $body) > self::MAX_TEXT) {
                return $again((string) __('Es muy largo. Resúmelo o sube el resto en un PDF.'), $uploads);
            }
            if ($body === null && $uploads === [] || $body === null && $action === 'otro') {
                return $again((string) ($action === 'agregar' ? __('Escribe algo o sube un archivo.') : __('Cuéntanos qué pasó.')), $uploads);
            }
            $files = CaseUploads::files($uploads);

            return $this->done($request, $publicKey, $case, $action, $again, $uploads, fn (): SupportCase => match ($action) {
                'agregar' => $this->desk->add($case, 'customer', (string) $body, $files, $clientId),
                'reabrir' => $this->desk->reopen($case, 'customer', $body, $files, clientId: $clientId),
                default => $this->another($workspace, $case, (string) $body, $files, $clientId),
            });
        });
    }

    /** POST p/{publicKey}/caso/{token}/archivo {file}: uno a la vez, antes de enviar */
    public function upload(Request $request, string $publicKey, string $token): Response
    {
        return $this->with($request, $publicKey, $token, 'up', 40, fn (Workspace $workspace, SupportCase $case): Response => CaseFormController::received($request, $workspace, self::scope($case)));
    }

    /** GET p/{publicKey}/caso/{token}/archivo/{file}[?ver=1] */
    public function file(Request $request, string $publicKey, string $token, string $file): Response
    {
        return $this->with($request, $publicKey, $token, 'case-file', 120, function (Workspace $workspace, SupportCase $case) use ($request, $file): Response {
            $row = SupportCaseFile::findByPublicId($file);

            return $row !== null && $row->case_id === $case->id && $row->visible ? CaseFiles::response($row, $request->query('ver') === '1') : $this->public->missing($workspace);
        });
    }

    /**
     * Hace el paso y vuelve a la página, o la pinta con lo que pasó.
     *
     * @param  callable(string|null, list<Upload>, int): Response  $again
     * @param  list<Upload>  $uploads
     * @param  callable(): SupportCase  $do
     */
    private function done(Request $request, string $publicKey, SupportCase $case, string $action, callable $again, array $uploads, callable $do): Response
    {
        try {
            $now = $do();
        } catch (CaseRefused $e) {
            return $again((string) match ($e->reason) {
                'closed' => __('Este caso ya tiene respuesta. Mírala aquí y, si no quedó resuelto, dilo abajo.'),
                'open' => __('Este caso ya está abierto. Si quieres contarnos algo más, agrégalo abajo.'),
                'late' => __('Ya pasaron los siete días para volver a abrirlo. Abajo puedes abrir otro: queda unido a este.'),
                'cancelled' => __('Este caso se anuló.'),
                'rating' => __('Elige de 1 a 5.'),
                'full' => __('Este caso ya tiene muchos archivos. Cuéntanos con palabras lo que falta.'),
                'files', 'file_type', 'file_size' => CaseFilesField::say($e->reason),
                default => __('No pudimos guardarlo. Vuelve a intentarlo.'),
            }, $uploads, in_array($e->reason, ['closed', 'open', 'late', 'cancelled'], true) ? 409 : 422);
        }
        CaseUploads::drop($uploads);

        return $this->back($request, $publicKey, $now, $action);
    }

    private function back(Request $request, string $publicKey, SupportCase $now, string $action): Response
    {
        $url = CaseFormController::base($publicKey).'/caso/'.CaseLink::token($now).($action === 'otro' ? '?nuevo=1' : '?hecho='.self::ACTIONS[$action]);

        return $request->expectsJson() ? CaseFormController::json(['url' => $url]) : redirect()->to($url, 303)->withHeaders(['Cache-Control' => 'no-store, private']);
    }

    /** Lo mismo ya se había guardado: la red se cortó antes de que viera la respuesta, o tocó dos veces. */
    private function made(SupportCase $case, string $action, string $clientId): ?SupportCase
    {
        if ($action === 'otro') {
            return SupportCase::query()->where('client_id', $clientId)->first();
        }

        return SupportCaseEvent::query()->where('case_id', $case->id)->where('client_id', $clientId)->exists() ? $case : null;
    }

    /**
     * Uno nuevo que dice de cuál viene, cuando ya no se puede reabrir. Es de la misma persona, y lo que se sabía de ella sigue igual.
     *
     * @param  list<UploadedFile>  $files
     */
    private function another(Workspace $workspace, SupportCase $case, string $body, array $files, string $clientId): SupportCase
    {
        $contact = Contact::query()->find($case->contact_id);
        $kind = CaseForm::usable($workspace, $case->kind);
        if ($contact === null || $kind === null || $case->isOpen()) {
            throw CaseRefused::because($case->isOpen() ? 'open' : 'erased');
        }

        return $this->desk->open(new CaseInput(kind: $kind, what: $body, contact: $contact, orderId: $case->order_id, reference: $case->reference, parentId: $case->id, known: $case->known, files: $files, sender: $case->sender), 'form', null, $clientId);
    }

    /** @param  array<array-key, mixed>  $uploads  los que ya subieron (`CaseUploads::find`) */
    private function again(Request $request, Workspace $workspace, SupportCase $case, string $publicKey, string $action, ?string $body, ?string $error, array $uploads, int $status): Response
    {
        if ($request->expectsJson()) {
            return CaseFormController::json(['error' => $error, 'moved' => $status === 409], $status);
        }

        return $this->render($workspace, SupportCase::query()->findOrFail($case->id), $publicKey, ['error' => $error, 'failed' => $action, 'body' => $body, 'uploads' => $uploads], $status);
    }

    /** @param  array<string, mixed>  $more */
    private function render(Workspace $workspace, SupportCase $case, string $publicKey, array $more = [], int $status = 200): Response
    {
        $base = CaseFormController::base($publicKey);

        return $this->public->view('cases.page', $workspace, $more + $this->page->of($workspace, $case) + [
            'base' => $base, 'self' => $base.'/caso/'.CaseLink::token($case), 'stamp' => FormStamp::issue(PublicCases::stampScope($workspace)), 'preview' => false,
        ], $status);
    }

    private static function scope(SupportCase $case): string
    {
        return 'case:'.$case->id;
    }

    /** @param  callable(Workspace, SupportCase): Response  $answer */
    private function with(Request $request, string $publicKey, string $token, string $bucket, int $perMinute, callable $answer): Response
    {
        $found = $this->public->resolve($publicKey);
        if ($found === null || CaseLimits::tooMany($request, $bucket, $perMinute)) {
            return $request->expectsJson() ? CaseFormController::json(['error' => __('Espera un minuto y vuelve a intentarlo.')], $found === null ? 404 : 429) : $this->public->missing(null, $found === null ? 404 : 429);
        }

        return PublicCases::run($found[0], function () use ($found, $token, $answer): Response {
            $case = CaseLink::find($found[0], $token);

            return $case !== null ? $answer($found[0], $case) : $this->public->missing($found[0]);
        });
    }
}
