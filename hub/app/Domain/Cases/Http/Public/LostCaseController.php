<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Public;

use App\Domain\Bookings\Http\Public\BookingContactForm;
use App\Domain\Cases\Jobs\SendLostCaseLink;
use App\Domain\Cases\Support\CaseClaim;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Cases\Support\CaseLimits;
use App\Domain\Contacts\Actions\ChangeContactAddress;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\BotSignals;
use App\Support\Net\ClientIp;
use App\Support\Net\FormStamp;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * «¿Ya tienes un caso? Pide tu enlace» (0.91.0, docs/diseno/casos-pqr-ayuda.md §4): `/p/{clave}/pqr/mi-caso`. **Contesta lo mismo exista o no**
 * ese caso, y sin buscarlo: lo mira `SendLostCaseLink` en la cola, así ni el texto ni el tiempo lo dicen. Sirve aunque el formulario esté
 * apagado: el equipo y el agente también abren casos.
 */
final class LostCaseController
{
    public function __construct(private readonly PublicCases $public) {}

    /** GET p/{publicKey}/pqr/mi-caso; con `?listo=1042`, lo que se ve después de pedirlo */
    public function ask(Request $request, string $publicKey): Response
    {
        $asked = is_string($request->query('listo')) && preg_match('/^\d{1,7}$/', $request->query('listo')) === 1 ? (int) $request->query('listo') : null;

        return $this->with($request, $publicKey, 'page', 90, fn (Workspace $workspace): Response => $this->page($workspace, $publicKey, asked: $asked));
    }

    /** POST p/{publicKey}/pqr/mi-caso {number, contact, t} */
    public function send(Request $request, string $publicKey): Response
    {
        return $this->with($request, $publicKey, 'link', 6, function (Workspace $workspace) use ($request, $publicKey): Response {
            $old = ['number' => BookingContactForm::clean($request->input('number')), 'contact' => BookingContactForm::clean($request->input('contact'))];
            $number = preg_match('/^\D*(\d{1,7})\D*$/', (string) $old['number'], $m) === 1 ? (int) $m[1] : null;
            [$type, $value] = $this->address($workspace, (string) $old['contact']);
            $errors = array_filter([
                'number' => $number === null ? (string) __('Escribe el número de tu caso. Está en el mensaje o en la página que viste al abrirlo.') : null,
                'contact' => $value === null ? (string) __('Escribe el correo o el WhatsApp completo con el que lo abriste.') : null,
            ]);
            $age = FormStamp::age(PublicCases::stampScope($workspace), $request->input('t'));
            $now = now()->getTimestamp();
            $notice = match (true) {
                $errors !== [] => null,
                $age === null => __('La página estuvo abierta mucho tiempo. Envíalo otra vez.'),
                BotSignals::trapped($request->all()) => __('No pudimos enviarlo la primera vez. Revisa lo que escribiste y envíalo otra vez.'),
                BotSignals::tooFast($now - $age, $now) => BotSignals::tooFastNotice(),
                default => null,
            };
            if ($errors !== [] || $notice !== null || $number === null || $value === null) {
                return $this->page($workspace, $publicKey, $old, $errors, $notice !== null ? (string) $notice : null, 422, $request->input('t'));
            }
            if (! CaseLimits::allow('ask:'.$workspace->id.':'.ClientIp::key($request), CaseLimits::max('links_per_network_per_day'))) {
                return $this->page($workspace, $publicKey, $old, [], (string) __('Hoy ya se pidieron muchos enlaces desde tu conexión. Escríbenos directamente.'), 429);
            }
            SendLostCaseLink::dispatch($workspace->id, $number, $type, $value);

            return redirect()->to(CaseFormController::base($publicKey).'/pqr/mi-caso?listo='.$number, 303)->withHeaders(['Cache-Control' => 'no-store, private']);
        });
    }

    /**
     * @param  array<string, string|null>  $old
     * @param  array<string, string>  $errors
     */
    private function page(Workspace $workspace, string $publicKey, array $old = [], array $errors = [], ?string $notice = null, int $status = 200, mixed $stamp = null, ?int $asked = null): Response
    {
        return $this->public->view('cases.lost', $workspace, [
            'base' => CaseFormController::base($publicKey), 'old' => $old, 'errors' => $errors, 'notice' => $notice, 'asked' => $asked, 'wa' => $asked !== null ? CaseClaim::askUrl($workspace, $asked) : null,
            'ways' => $status === 429 ? PublicCases::ways($workspace) : null, 'stamp' => FormStamp::keep(PublicCases::stampScope($workspace), $stamp),
            'title' => CaseForm::isOpen($workspace) ? CaseForm::name($workspace) : null,
        ], $status);
    }

    /** @param  callable(Workspace): Response  $answer */
    private function with(Request $request, string $publicKey, string $bucket, int $perMinute, callable $answer): Response
    {
        $found = $this->public->resolve($publicKey);
        if ($found === null || CaseLimits::tooMany($request, $bucket, $perMinute)) {
            return $this->public->missing(null, $found === null ? 404 : 429);
        }

        return PublicCases::run($found[0], fn (): Response => $answer($found[0]));
    }

    /** @return array{0: 'email'|'phone', 1: string|null}  null: ni un correo ni un teléfono completo */
    private function address(Workspace $workspace, string $typed): array
    {
        if (str_contains($typed, '@')) {
            return ['email', ChangeContactAddress::normalize($workspace, ChangeContactAddress::EMAIL, $typed)];
        }

        return ['phone', ChangeContactAddress::normalize($workspace, ChangeContactAddress::PHONE, $typed)];
    }
}
