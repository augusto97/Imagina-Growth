<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Http\Public;

use App\Domain\Contacts\Actions\ChangeContactAddress;
use App\Domain\Privacy\Actions\CreateDataRequest;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Net\BotSignals;
use App\Support\Net\ClientIp;
use App\Support\Net\FormStamp;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * /legal/datos/{negocio}: el formulario con el que una persona pide una copia de sus datos o que los borren (0.78.0,
 * cumplimiento.md §9). Sin sesión ni CSRF. Responde lo mismo exista o no la persona, y no entrega ni borra nada: deja la
 * solicitud para que el negocio confirme quién la hizo.
 */
final class DataRequestFormController
{
    /** Solicitudes de una misma red en una hora por negocio. */
    private const PER_HOUR = 5;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET legal/datos/{workspace} */
    public function show(string $workspace): Response
    {
        $ws = $this->workspace($workspace);

        return $ws === null ? $this->missing() : $this->form($ws);
    }

    /** POST legal/datos/{workspace} {kind: access|delete, who} */
    public function store(Request $request, string $workspace, CreateDataRequest $create): Response
    {
        $ws = $this->workspace($workspace);
        if ($ws === null) {
            return $this->missing();
        }

        return $this->current->run($ws, function () use ($request, $ws, $create): Response {
            $kind = $request->input('kind') === 'delete' ? 'delete' : 'access';
            $who = is_string($request->input('who')) ? mb_substr(trim((string) $request->input('who')), 0, 254) : '';
            $age = FormStamp::age(self::scope($ws), $request->input('t'));
            $now = now()->getTimestamp();
            if (BotSignals::trapped($request->all())) {
                return $this->form($ws);
            }
            if ($age === null) {
                return $this->form($ws, __('La página estuvo abierta mucho tiempo. Revisa tus datos y vuelve a enviarlos.'), $kind, $who, 422);
            }
            // Con el dato puesto por el navegador se envía enseguida: vuelve con lo que escribió y un aviso (0.84.0).
            if (BotSignals::tooFast($now - $age, $now)) {
                return $this->form($ws, BotSignals::tooFastNotice(), $kind, $who, 422, $request->input('t'));
            }
            $field = str_contains($who, '@') ? ChangeContactAddress::EMAIL : ChangeContactAddress::PHONE;
            $value = $who === '' ? null : ChangeContactAddress::normalize($ws, $field, $who);
            if ($value === null) {
                return $this->form($ws, __('Escribe el correo completo o el número de WhatsApp con el que te conoce el negocio.'), $kind, $who, 422);
            }
            $limit = 'igr-data-request:'.$ws->id.':'.ClientIp::key($request);
            if (RateLimiter::tooManyAttempts($limit, self::PER_HOUR)) {
                return $this->form($ws, __('Recibimos varias solicitudes desde tu conexión. Espera una hora y vuelve a intentarlo.'), $kind, $who, 429);
            }
            RateLimiter::hit($limit, 3600);
            // Si ya la pidió y sigue pendiente, es la misma: conserva su plazo.
            $pending = DataRequest::query()->where('kind', $kind)->where('status', 'pending')->latest('created_at')->limit(500)->get()
                ->first(fn (DataRequest $r) => $r->requester === $value);
            $model = $pending ?? $create->handle($ws, CreateDataRequest::contactFor($ws, $value), $kind, $value, 'public_form');

            return $this->view('privacy.request-sent', $ws, ['kind' => $kind, 'due' => $model->due_at instanceof CarbonInterface
                ? $model->due_at->copy()->setTimezone((string) $ws->timezone)->locale('es')->isoFormat('D [de] MMMM [de] YYYY') : null]);
        });
    }

    private function workspace(string $publicId): ?Workspace
    {
        $ws = Workspace::findByPublicId($publicId);

        return $ws === null || WorkspaceClosure::isClosed($ws) ? null : $ws;
    }

    private function form(Workspace $ws, ?string $error = null, string $kind = 'access', string $who = '', int $status = 200, mixed $stamp = null): Response
    {
        return $this->view('privacy.request-form', $ws, [
            'action' => url()->current(), 'stamp' => FormStamp::keep(self::scope($ws), $stamp), 'error' => $error, 'kind' => $kind, 'who' => $who,
        ], $status);
    }

    private function missing(): Response
    {
        return response()->view('messaging.link-missing', [], 404);
    }

    /** @param array<string, mixed> $data */
    private function view(string $view, Workspace $ws, array $data, int $status = 200): Response
    {
        $name = $this->current->run($ws, fn () => BusinessProfile::for($ws)['name']);

        return response()->view($view, $data + ['brand' => $name !== '' ? $name : $ws->name], $status)
            ->withHeaders(['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex']);
    }

    private static function scope(Workspace $ws): string
    {
        return 'data-request:'.$ws->id;
    }
}
