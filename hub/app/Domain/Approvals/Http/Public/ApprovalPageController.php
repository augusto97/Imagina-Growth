<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Http\Public;

use App\Domain\Approvals\Actions\AnswerApproval;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\AnsweredFrom;
use App\Domain\Approvals\Support\ApprovalLink;
use App\Domain\Approvals\Support\Approver;
use App\Domain\Approvals\Support\LinkPreview;
use App\Domain\Approvals\Support\LinkVisitor;
use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Cases\Http\Public\PublicCases;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Support\Net\PublicLimit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * La página donde alguien aprueba una campaña (0.94.0, docs/diseno/para-la-agencia.md §3): `/p/{clave}/aprobar/{clave del enlace}`. Sin cuenta,
 * sin sesión y sin JavaScript también, con la marca de la agencia o, si no hay, la del negocio.
 *
 * **Abrir no es aprobar:** un `GET` nunca cambia nada, y a los programas que abren el enlace para mostrar una vista previa se les da una
 * portada sin el contenido. Responde solo un `POST` con el botón y con la huella de lo que la persona tenía en la pantalla. No se puede
 * mostrar dentro de otra página: nadie puede poner su botón debajo del nuestro. Quien la pidió la abre con su panel abierto y solo la ve
 * (`LinkVisitor`).
 */
final class ApprovalPageController
{
    public function __construct(private readonly PublicCases $public, private readonly Branding $branding, private readonly ApprovalPage $page) {}

    /** GET p/{publicKey}/aprobar/{token}[?hecho=si|todas|algunas|cambio][&ver=1] */
    public function show(Request $request, string $publicKey, string $token): Response
    {
        return $this->with($request, $publicKey, $token, 'views', fn (Workspace $workspace, ApprovalRequest $approval): Response => LinkPreview::is($request) && $request->query('ver') !== '1'
            ? $this->view('approvals.cover', $workspace, ['self' => self::path($publicKey, $token)])
            : $this->render($workspace, $approval, LinkVisitor::of($request, $workspace, $approval), $publicKey, $token, done: is_string($request->query('hecho')) ? $request->query('hecho') : null));
    }

    /** POST p/{publicKey}/aprobar/{token} {do: approve:aqi | approve_all | change:aqi, seen: {aqi: huella}, comment?: {aqi: texto}, name?} */
    public function answer(Request $request, string $publicKey, string $token, AnswerApproval $answer): Response
    {
        return $this->with($request, $publicKey, $token, 'answers', function (Workspace $workspace, ApprovalRequest $approval) use ($request, $publicKey, $token, $answer): Response {
            $visitor = LinkVisitor::of($request, $workspace, $approval);
            if (! $visitor->answers) {
                return $this->back($publicKey, $token); // la página le dice por qué
            }
            [$do, $id] = [...explode(':', self::word($request->input('do')), 2), ''];
            $seen = $this->texts($request->input('seen'), 64);
            $comments = $this->texts($request->input('comment'), 4000);
            $name = trim((string) preg_replace('/\s+/u', ' ', self::word($request->input('name'))));
            $again = fn (string $error, string $field): Response => $this->render($workspace, $approval, $visitor, $publicKey, $token, ['error' => $error, 'failed' => $field, 'comments' => $comments, 'name' => $name], 422);
            if (mb_strlen($name) > Approver::NAME) {
                return $again((string) __('Ese nombre es muy largo.'), 'name');
            }
            $by = $name !== '' ? $name : ($visitor->name() ?? (mb_substr(trim(self::word($request->input('as'))), 0, Approver::NAME) ?: (string) $approval->approver_name));
            $userId = $name === '' ? $visitor->user?->id : null; // quien escribe otro nombre no es quien tiene la cuenta abierta
            $from = AnsweredFrom::of($request);
            $byId = $approval->items->toBase()->keyBy(fn (ApprovalItem $i): string => $i->publicId());
            if ($do === 'change') {
                $item = $byId->get($id);
                $comment = trim($comments[$id] ?? '');
                if ($item === null) {
                    return $this->back($publicKey, $token);
                }
                if (mb_strlen($comment) < 2) {
                    return $again((string) __('Escribe qué quieres cambiar.'), $id);
                }
                if (mb_strlen($comment) > 1000) {
                    return $again((string) __('Es muy largo. Cuéntalo en menos palabras.'), $id);
                }
                $result = $answer->askChange($workspace, $item, $seen[$id] ?? '', $comment, $by, $userId, $from);

                return $this->back($publicKey, $token, $result === AnswerApproval::DONE ? 'cambio' : null);
            }
            $wanted = match ($do) {
                'approve' => $byId->only([$id]),
                'approve_all' => $byId->only(array_keys($seen)),
                default => $byId->only([]),
            };
            $results = array_values($answer->approve($workspace, $approval, $wanted->mapWithKeys(fn (ApprovalItem $i, string $key): array => [$i->id => $seen[$key] ?? ''])->all(), $by, $userId, $from));
            $done = array_filter($results, fn (string $r): bool => in_array($r, [AnswerApproval::DONE, AnswerApproval::ALREADY], true));

            return $this->back($publicKey, $token, match (true) {
                $done === [] => null,
                count($done) < count($results) => 'algunas',
                default => count($done) > 1 ? 'todas' : 'si',
            });
        });
    }

    /** GET p/{publicKey}/aprobar/{token}/correo/{item}/{version}: el correo completo, solo, dentro de su marco. */
    public function mail(Request $request, string $publicKey, string $token, string $item, string $version): Response
    {
        return $this->with($request, $publicKey, $token, 'mails', function (Workspace $workspace, ApprovalRequest $approval) use ($item, $version): Response {
            $found = $approval->items->first(fn (ApprovalItem $i): bool => $i->publicId() === $item);
            $message = $found !== null && ApprovalPage::shows($found) ? collect((array) $found->seen['versions'])->firstWhere('key', $version)['message'] ?? null : null;
            if (! is_array($message) || $message['kind'] !== 'email') {
                return $this->missing($workspace);
            }

            return response(self::document((string) $message['html']), 200, self::HEADERS + [
                'Content-Type' => 'text/html; charset=utf-8',
                // Ni un código de ese correo corre, ni aquí ni abierto en otra pestaña: `default-src 'none'` y el marco sin permisos.
                'Content-Security-Policy' => "default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline' https:; font-src https: data:; form-action 'none'; frame-ancestors 'self'; base-uri 'none'; sandbox allow-same-origin allow-popups allow-popups-to-escape-sandbox",
            ]);
        });
    }

    /** El correo como una página completa. Sus enlaces abren aparte: adentro del marco, la página de la tienda se vería cortada. */
    private static function document(string $html): string
    {
        $base = '<base target="_blank">';
        $done = (string) preg_replace_callback('/<head(?:\s[^>]*)?>/i', fn (array $m): string => $m[0].$base, $html, 1, $found);

        return $found > 0 ? $done : '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'.$base.'</head><body>'.$html.'</body></html>';
    }

    private const HEADERS = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff'];

    /** @param  array<string, mixed>  $more */
    private function render(Workspace $workspace, ApprovalRequest $approval, LinkVisitor $visitor, string $publicKey, string $token, array $more = [], int $status = 200, ?string $done = null): Response
    {
        $page = $this->page->of($workspace, $approval, $done);

        return $this->view('approvals.page', $workspace, $more + ['person' => $visitor->name() ?? $page['person']] + $page + [
            // Solo la ve: de quién es la cuenta abierta en ese navegador, y a quién le toca responder.
            'only' => $visitor->answers ? null : ['account' => (string) $visitor->user?->name, 'person' => (string) $approval->approver_name, 'who' => Approver::first($approval->approver_name)],
            'self' => self::path($publicKey, $token), 'error' => null, 'failed' => null, 'comments' => [], 'name' => '',
        ], $status);
    }

    private function back(string $publicKey, string $token, ?string $done = null): Response
    {
        return redirect()->to(self::path($publicKey, $token).($done !== null ? '?hecho='.$done : ''), 303)->withHeaders(['Cache-Control' => 'no-store, private']);
    }

    private static function path(string $publicKey, string $token): string
    {
        return '/p/'.rawurlencode($publicKey).'/aprobar/'.rawurlencode($token);
    }

    private static function word(mixed $given): string
    {
        return is_string($given) ? mb_substr($given, 0, 500) : '';
    }

    /**
     * Los textos que llegan por campaña, sin nada raro adentro.
     *
     * @return array<string, string>
     */
    private function texts(mixed $given, int $max): array
    {
        $out = [];
        foreach (is_array($given) ? array_slice($given, 0, 40, true) : [] as $key => $value) {
            if (is_string($value)) {
                $out[(string) $key] = mb_substr($value, 0, $max);
            }
        }

        return $out;
    }

    /** @param  callable(Workspace, ApprovalRequest): Response  $answer */
    private function with(Request $request, string $publicKey, string $token, string $bucket, callable $answer): Response
    {
        $wait = PublicLimit::attempt([[PublicLimit::network('approval-'.$bucket, $request), (int) config('igr-public.approvals.'.$bucket.'_per_network_per_minute'), 60]]);
        if ($wait !== null) {
            return $this->missing(null, 429)->withHeaders(['Retry-After' => (string) $wait]);
        }
        $found = $this->public->resolve($publicKey);
        if ($found === null) {
            return $this->missing(null);
        }

        return PublicBooking::run($found[0], function () use ($found, $token, $answer): Response {
            $approval = ApprovalLink::find($token);

            return $approval === null ? $this->missing($found[0]) : $answer($found[0], $approval->loadMissing('items.campaign', 'items.request'));
        });
    }

    private function missing(?Workspace $workspace, int $status = 404): \Illuminate\Http\Response
    {
        return $this->view('approvals.missing', $workspace, ['status' => $status], $status);
    }

    /** @param  array<string, mixed>  $data */
    private function view(string $view, ?Workspace $workspace, array $data, int $status = 200): \Illuminate\Http\Response
    {
        $nonce = Str::random(24);
        $brand = $workspace !== null ? $this->branding->for($workspace) : null;
        $agency = $brand !== null && $brand->fromAgency;
        $name = $workspace === null || $brand === null ? '' : ($agency ? $brand->name : PublicCases::business($workspace));
        $logo = $workspace === null || $brand === null ? null : ($agency ? $brand->logoUrl : BusinessProfile::logo($workspace));
        $color = $workspace === null || $brand === null ? null : ($agency ? null : BrandKit::color($workspace)) ?? $brand->primaryColor;

        return response()->view($view, $data + [
            'lang' => PublicBooking::lang($workspace),
            'business' => $name,
            'initial' => mb_strtoupper(mb_substr($name, 0, 1)),
            'logo' => is_string($logo) && preg_match('#^https?://#', $logo) === 1 ? $logo : null,
            'colors' => PublicCases::colors(is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1 ? $color : '#2563EB'),
            'poweredBy' => $agency ? null : $brand?->name,
            'index' => false,
            'nonce' => $nonce,
        ], $status)->withHeaders(self::HEADERS + [
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' https: data:; media-src 'self' https:; style-src 'unsafe-inline'; script-src 'nonce-{$nonce}'; frame-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }
}
