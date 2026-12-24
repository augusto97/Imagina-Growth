<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Public;

use App\Domain\Bookings\Http\Public\BookingContactForm;
use App\Domain\Cases\Actions\OpenCaseFromForm;
use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Exceptions\CaseFormFull;
use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Support\CaseFiles;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Cases\Support\CaseFormPreview;
use App\Domain\Cases\Support\CaseLimits;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Cases\Support\CaseUploads;
use App\Domain\Cases\Support\OrderProof;
use App\Domain\Contacts\Actions\ChangeContactAddress;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\BotSignals;
use App\Support\Net\FormStamp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * El formulario público de peticiones, quejas y reclamos (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): `/p/{clave}/pqr`. Sin sesión, sin CSRF y
 * sin JavaScript también. Al enviarlo se pasa a la página del caso, con su número, la fecha y para cuándo se responde.
 *
 * **Un reclamo no se pierde en silencio.** Si algo no deja recibirlo (falta un dato, la página estuvo abierta mucho tiempo, un robot, ya son
 * muchos hoy), vuelve con lo que la persona escribió, le dice qué hacer y por dónde más escribir. A un robot tampoco se le finge que quedó.
 *
 * @phpstan-import-type Upload from CaseUploads
 */
final class CaseFormController
{
    /** Lo que se vuelve a poner en su campo si algo falta. */
    private const FIELDS = ['kind', 'what', 'order', 'name', 'email', 'phone'];

    public function __construct(private readonly PublicCases $public, private readonly OpenCaseFromForm $open) {}

    /** GET p/{publicKey}/pqr[?tipo=claim&pedido=1234[&firma=…]]: con la firma de la tienda, el número lo dice ella (`OrderProof`). */
    public function show(Request $request, string $publicKey): Response
    {
        return $this->with($request, $publicKey, 'page', 90, function (Workspace $workspace, ?Site $site, bool $preview) use ($request, $publicKey): Response {
            $proof = OrderProof::read($site, $request->query(OrderProof::FIELD));

            return $this->page($workspace, $publicKey, ['kind' => $request->query('tipo'), 'order' => $proof->number ?? self::order($request->query('pedido')),
                OrderProof::FIELD => $proof !== null ? $request->query(OrderProof::FIELD) : null], preview: $preview);
        });
    }

    /** POST p/{publicKey}/pqr {kind, what, order?, firma?, name, email?, phone?, files[]?, photos[]?, t} */
    public function store(Request $request, string $publicKey): Response
    {
        return $this->with($request, $publicKey, 'send', 15, function (Workspace $workspace, ?Site $site, bool $preview) use ($request, $publicKey): Response {
            $old = array_map(fn (string $field): ?string => BookingContactForm::clean($request->input($field)), array_combine(self::FIELDS, self::FIELDS));
            $proof = OrderProof::read($site, $request->input(OrderProof::FIELD));
            $old['order'] = $proof->number ?? self::order($old['order']);
            $old[OrderProof::FIELD] = $proof !== null ? (string) $request->input(OrderProof::FIELD) : null;
            ['uploads' => $uploads, 'error' => $fileError, 'locked' => $locked] = CaseFilesField::take($request, $workspace, 'form');
            $again = fn (array $errors, ?string $notice = null, int $status = 422): Response => $this->again($request, $workspace, $publicKey, $old, $errors, $notice, $status, $uploads);

            [$errors, $phone] = $this->check($workspace, $old);
            if ($fileError !== null) {
                $errors['files'] = $fileError;
            }
            if ($errors !== []) {
                return $again($errors);
            }
            $age = FormStamp::age(PublicCases::stampScope($workspace), $request->input('t'));
            $now = now()->getTimestamp();
            $notice = match (true) {
                $age === null => (string) __('La página estuvo abierta mucho tiempo. Lo que escribiste sigue aquí: envíalo otra vez.'),
                // Un campo que las personas no ven: a veces lo llena el navegador. Vuelve vacío y la segunda vez sí se envía.
                BotSignals::trapped($request->all()) => (string) __('No pudimos enviarlo la primera vez. Revisa lo que escribiste y envíalo otra vez.'),
                BotSignals::tooFast($now - $age, $now) => BotSignals::tooFastNotice(),
                default => null,
            };
            if ($notice !== null) {
                return $again([], $notice);
            }
            try {
                $case = $this->open->handle($workspace, $site, ['kind' => (string) $old['kind'], 'what' => (string) $old['what'], 'order' => $old['order'], 'name' => (string) $old['name'], 'email' => $old['email'], 'phone' => $phone],
                    $uploads, (string) $request->input('t'), $request->ip(), $proof);
            } catch (CaseFormFull) {
                return $again([], (string) __('Hoy recibimos muchos casos y este no se guardó. Lo que escribiste sigue aquí: envíalo mañana o escríbenos por otro lado.'), 429);
            } catch (CaseRefused $e) {
                return $again(in_array($e->reason, ['files', 'file_type', 'file_size', 'full'], true) ? ['files' => CaseFilesField::say($e->reason)] : ['kind' => (string) __('Elige de qué se trata.')]);
            }
            $url = self::base($publicKey).'/caso/'.CaseLink::token($case).'?nuevo=1'.($locked ? '&pdf=1' : '');

            return $request->expectsJson() ? self::json(['url' => $url]) : redirect()->to($url, 303)->withHeaders(['Cache-Control' => 'no-store, private']);
        });
    }

    /** POST p/{publicKey}/pqr/archivo {file, t}: uno a la vez, antes de enviar. */
    public function upload(Request $request, string $publicKey): Response
    {
        return $this->with($request, $publicKey, 'up', 40, function (Workspace $workspace) use ($request): Response {
            if (FormStamp::age(PublicCases::stampScope($workspace), $request->input('t')) === null) {
                return self::json(['stamp' => FormStamp::issue(PublicCases::stampScope($workspace))], 409);
            }

            return self::received($request, $workspace, 'form');
        });
    }

    /** GET p/{publicKey}/pqr/ejemplo?vista=: la página de un caso de mentira, para que el dueño vea lo que verá el cliente. */
    public function sample(Request $request, string $publicKey, CasePage $page): Response
    {
        return $this->with($request, $publicKey, 'page', 90, fn (Workspace $workspace, ?Site $site, bool $preview): Response => $preview
            ? $this->public->view('cases.page', $workspace, $page->sample($workspace) + ['base' => self::base($publicKey), 'self' => '', 'stamp' => '', 'preview' => true]) : $this->public->missing($workspace));
    }

    /** El archivo que subió solo, guardado o con lo que pasó. */
    public static function received(Request $request, Workspace $workspace, string $scope): JsonResponse
    {
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            return self::json(['error' => __('Un archivo no alcanzó a subir. Inténtalo otra vez.')], 422);
        }
        try {
            $put = CaseFilesField::put($request, $workspace, $scope, $file);

            return self::json(['size' => CaseFilesField::size($put['size'])] + $put);
        } catch (CaseRefused $e) {
            return self::json(['error' => CaseFilesField::say($e->reason, $file)], $e->reason === 'full' ? 429 : 422);
        }
    }

    /** @param  array<string, mixed>  $data */
    public static function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    /** Todo cuelga de la misma clave con la que entró la persona. */
    public static function base(string $publicKey): string
    {
        return '/p/'.$publicKey;
    }

    /** @param  callable(Workspace, Site|null, bool): Response  $answer */
    private function with(Request $request, string $publicKey, string $bucket, int $perMinute, callable $answer): Response
    {
        $found = $this->public->resolve($publicKey);
        if ($found === null || CaseLimits::tooMany($request, $bucket, $perMinute)) {
            return $request->expectsJson() ? self::json(['notice' => __('Espera un minuto y vuelve a intentarlo.')], $found === null ? 404 : 429) : $this->public->missing(null, $found === null ? 404 : 429);
        }
        [$workspace, $site] = $found;

        return PublicCases::run($workspace, function () use ($request, $workspace, $site, $answer): Response {
            $preview = $request->isMethod('GET') && CaseFormPreview::apply($workspace, $request->query('vista'));
            if (! $preview && ! CaseForm::isOpen($workspace)) {
                return $request->expectsJson() ? self::json(['notice' => __('Este formulario ya no recibe mensajes. Escríbele directamente al negocio.')], 404) : $this->public->missing($workspace);
            }

            return $answer($workspace, $site, $preview);
        });
    }

    /**
     * Lo que falta o está mal, por campo, y el teléfono como se marca.
     *
     * @param  array<string, string|null>  $data
     * @return array{0: array<string, string>, 1: string|null}
     */
    private function check(Workspace $workspace, array $data): array
    {
        $errors = BookingContactForm::flat(Validator::make($data, [
            'kind' => ['required', Rule::in(CaseSettings::kinds($workspace))],
            'what' => ['required', 'string', 'min:3', 'max:'.CaseDesk::MAX_TEXT],
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'email' => ['nullable', 'email', 'max:190'],
        ], [
            'kind.*' => __('Elige de qué se trata.'),
            'what.max' => __('Es muy largo. Resúmelo o sube el resto en un PDF.'),
            'what.*' => __('Cuéntanos qué pasó.'),
            'name.max' => __('Escribe un nombre más corto.'),
            'name.*' => __('Escribe tu nombre.'),
            'email.*' => __('Ese correo no está bien escrito. Revísalo.'),
        ])->errors()->toArray());
        $phone = $data['phone'] !== null ? ChangeContactAddress::normalize($workspace, ChangeContactAddress::PHONE, $data['phone']) : null;
        if ($data['phone'] !== null && $phone === null) {
            $errors['phone'] = (string) __('Ese número no está completo. Si es de otro país, escríbelo con su indicativo.');
        }
        if ($data['phone'] === null && $data['email'] === null) {
            $errors['email'] = self::hasWhatsApp() ? (string) __('Escribe tu correo o tu WhatsApp: con uno de los dos basta.') : (string) __('Escribe tu correo o tu teléfono: con uno de los dos basta.');
        }

        return [$errors, $phone];
    }

    /**
     * El formulario otra vez, con lo que la persona escribió y lo que hay que corregir.
     *
     * @param  array<string, string|null>  $old
     * @param  array<string, string>  $errors
     * @param  list<Upload>  $uploads
     */
    private function again(Request $request, Workspace $workspace, string $publicKey, array $old, array $errors, ?string $notice, int $status, array $uploads): Response
    {
        $scope = PublicCases::stampScope($workspace);
        $stamp = FormStamp::keep($scope, $request->input('t'));
        if ($request->expectsJson()) {
            return self::json(['errors' => (object) $errors, 'notice' => $notice, 'stamp' => $stamp, 'files' => array_column($uploads, 'key'), 'ways' => $status === 429 ? PublicCases::ways($workspace) : null], $status);
        }

        return $this->page($workspace, $publicKey, $old, $errors, $notice, $status, $uploads, $stamp);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, string>  $errors
     * @param  list<Upload>  $uploads
     */
    private function page(Workspace $workspace, string $publicKey, array $old, array $errors = [], ?string $notice = null, int $status = 200, array $uploads = [], ?string $stamp = null, bool $preview = false): Response
    {
        $kinds = CaseForm::kinds($workspace);
        $picked = array_values(array_intersect([$old['kind'] ?? null, count($kinds) === 1 ? $kinds[0]['value'] : null], array_column($kinds, 'value')))[0] ?? null;
        $settings = CaseForm::for($workspace);

        return $this->public->view('cases.form', $workspace, [
            'base' => self::base($publicKey), 'title' => CaseForm::name($workspace), 'intro' => $settings['intro'], 'kinds' => $kinds, 'picked' => $picked, 'old' => $old,
            'errors' => $errors, 'notice' => $notice, 'ways' => $status === 429 ? PublicCases::ways($workspace) : null, 'uploads' => $uploads, 'limits' => CaseFiles::limits(), 'maxText' => CaseDesk::MAX_TEXT,
            'stamp' => $stamp ?? FormStamp::issue(PublicCases::stampScope($workspace)), 'preview' => $preview, 'whatsapp' => self::hasWhatsApp(),
            'authority' => CaseForm::authority($workspace), 'dataUrl' => url('legal/datos/'.$workspace->publicId()), 'policyUrl' => self::policy($workspace),
            'canonical' => CaseForm::url($workspace), 'texts' => CaseFilesField::texts(),
        ], $status, $settings['index'] && ! $preview && $status === 200);
    }

    /** El número como se busca: sin «#», sin «pedido» ni espacios. */
    private static function order(mixed $value): ?string
    {
        $text = is_string($value) ? trim((string) preg_replace(['/[\p{C}]+/u', '/^\s*(?:pedido|orden|factura|n[°º.]?|no\.|#)\s*[#:]?\s*/iu'], ['', ''], $value)) : '';

        return $text !== '' ? mb_substr($text, 0, 40) : null;
    }

    private static function hasWhatsApp(): bool
    {
        return ChannelAccount::defaultFor(Channel::WhatsApp) !== null;
    }

    private static function policy(Workspace $workspace): ?string
    {
        $url = $workspace->getAttribute('privacy_policy_url');

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }
}
