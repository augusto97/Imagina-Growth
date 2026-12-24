<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Http\Public;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\HelpPage\Actions\RecordHelpFeedback;
use App\Domain\HelpPage\Support\HelpCache;
use App\Domain\HelpPage\Support\HelpLinks;
use App\Domain\HelpPage\Support\HelpMarkdown;
use App\Domain\HelpPage\Support\HelpPagePreview;
use App\Domain\HelpPage\Support\HelpSearch;
use App\Domain\HelpPage\Support\HelpSettings;
use App\Domain\HelpPage\Support\HelpSlug;
use App\Domain\HelpPage\Support\HelpTheme;
use App\Domain\HelpPage\Support\HelpTopics;
use App\Domain\Loyalty\Support\MoneyText;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Ingest\Http\SiteResolver;
use App\Support\Ids\PrefixedId;
use App\Support\Net\BotSignals;
use App\Support\Net\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * La página de ayuda del negocio (0.91.0, docs/diseno/casos-pqr-ayuda.md §6): `/p/{clave}/ayuda`. Sin sesión, sin cookies y **sin JavaScript**: el
 * buscador y «¿Te sirvió?» son formularios de los de siempre. Todo sale de `HelpCache`, que solo tiene lo que está a la vista; una dirección que no
 * está ahí dice lo mismo exista o no. El buscador no gasta IA.
 *
 * @phpstan-import-type Row from HelpCache
 */
final class HelpCenterController
{
    /** Cuántas respuestas de cada tema salen al entrar. */
    private const PER_TOPIC = 5;

    /** Cuántas por página en un tema. */
    private const PER_PAGE = 60;

    public function __construct(private readonly SiteResolver $sites, private readonly PublicBooking $public, private readonly Branding $branding, private readonly RecordHelpFeedback $feedback) {}

    /** GET p/{publicKey}/ayuda[?q=] */
    public function home(Request $request, string $publicKey): Response
    {
        return $this->with($request, $publicKey, function (Workspace $workspace, HelpContext $page) use ($request): Response {
            if ($page->query !== '') {
                $found = HelpSearch::find(HelpCache::entries($workspace), $page->query);
                if ($found === [] && ! $page->preview && self::isPerson($request)) {
                    $this->feedback->missed($workspace, $page->query, ClientIp::key($request));
                }

                return $this->view('help.search', $workspace, $page, ['rows' => $found, 'topics' => $this->topics($workspace)]);
            }

            return $this->view('help.home', $workspace, $page, ['topics' => $this->topics($workspace, self::PER_TOPIC)], index: HelpCache::rows($workspace) !== []);
        });
    }

    /** GET p/{publicKey}/ayuda/tema/{topic}[?pagina=2] */
    public function topic(Request $request, string $publicKey, string $topic): Response
    {
        return $this->with($request, $publicKey, function (Workspace $workspace, HelpContext $page) use ($request, $topic): Response {
            $found = collect($this->topics($workspace))->firstWhere('key', HelpSlug::clean($topic));
            if ($found === null) {
                return $this->gone($workspace, $page);
            }
            $pages = (int) ceil($found['count'] / self::PER_PAGE);
            $at = max(1, min($pages, (int) $request->query('pagina', '1')));

            return $this->view('help.topic', $workspace, $page, [
                'topic' => $found, 'rows' => array_slice($found['rows'], ($at - 1) * self::PER_PAGE, self::PER_PAGE), 'at' => $at, 'pages' => $pages,
                'path' => '/tema/'.$found['key'].($at > 1 ? '?pagina='.$at : ''),
            ], index: true);
        });
    }

    /** GET p/{publicKey}/ayuda/{slug}[?q=lo que buscaba][&r=si|no|gracias] */
    public function show(Request $request, string $publicKey, string $slug): Response
    {
        return $this->with($request, $publicKey, function (Workspace $workspace, HelpContext $page) use ($request, $slug): Response {
            $clean = HelpSlug::clean($slug);
            $answer = HelpCache::answer($workspace, $clean);
            if ($answer === null) {
                return $this->gone($workspace, $page);
            }
            if ($clean !== $slug) {
                return redirect()->to($page->url('/'.$clean), 301);
            }
            $topics = HelpSettings::topics($workspace);
            $more = array_values(array_filter(HelpCache::rows($workspace), fn (array $row): bool => $row['topic'] === $answer['topic'] && $row['slug'] !== $clean));
            $said = $request->query('r');

            return $this->view('help.answer', $workspace, $page, [
                'answer' => $answer, 'more' => array_slice($more, 0, self::PER_TOPIC), 'path' => '/'.$clean,
                'topic' => $answer['topic'] !== null ? ['key' => $answer['topic'], 'name' => $topics[$answer['topic']] ?? ''] : ['key' => HelpTopics::OTHER, 'name' => (string) __('Otras preguntas')],
                'said' => is_string($said) && in_array($said, ['si', 'no', 'gracias'], true) ? $said : null,
                'summary' => HelpMarkdown::cut($answer['plain'], 155),
            ], index: $page->query === '' && $said === null);
        });
    }

    /** POST p/{publicKey}/ayuda/{slug}/sirvio {r: si|no, q?} o {falta, q?} */
    public function vote(Request $request, string $publicKey, string $slug): Response
    {
        return $this->with($request, $publicKey, function (Workspace $workspace, HelpContext $page) use ($request, $slug): Response {
            $clean = HelpSlug::clean($slug);
            $answer = HelpCache::answer($workspace, $clean);
            if ($answer === null) {
                return $this->gone($workspace, $page);
            }
            $wanted = is_string($request->input('falta')) ? $request->input('falta') : null;
            $helped = $request->input('r') === 'si';
            // Un robot recibe la misma respuesta: así no sabe que no se anotó.
            if (! $page->preview && self::isPerson($request) && ! BotSignals::crossSite($request, [$request->getHost()]) && ! BotSignals::trapped($request->all())) {
                $who = ClientIp::key($request);
                $wanted !== null ? $this->feedback->wanted($workspace, $answer['ref'], $wanted, $who) : $this->feedback->voted($workspace, $answer['ref'], $helped, $page->query, $who);
            }
            $said = $wanted !== null ? 'gracias' : ($helped ? 'si' : 'no');

            return redirect()->to($page->url('/'.$clean, ['r' => $said]).'#te-sirvio', 303)->withHeaders(['Cache-Control' => 'no-store, private']);
        });
    }

    /** @param callable(Workspace, HelpContext): Response $answer */
    private function with(Request $request, string $publicKey, callable $answer): Response
    {
        $workspace = $this->business($publicKey);
        if ($workspace === null) {
            return $this->view('help.missing', null, new HelpContext('/p/'.rawurlencode($publicKey).'/ayuda'), ['ways' => []], 404);
        }

        return PublicBooking::run($workspace, function () use ($request, $workspace, $publicKey, $answer): Response {
            $preview = HelpPagePreview::apply($workspace, $request->query('vista'));
            $query = $request->input('q');
            $page = new HelpContext('/p/'.$publicKey.'/ayuda', is_string($query) ? mb_substr(Str::squish(mb_scrub($query)), 0, HelpSearch::QUERY_MAX) : '', $preview ? (string) $request->query('vista') : null);
            if ($this->public->limited($request, 'ayuda', 90)) {
                return $this->view('help.busy', $workspace, $page, [], 429);
            }

            // Apagada: ni las respuestas ni si las hay.
            return HelpSettings::for($workspace)['on'] ? $answer($workspace, $page) : $this->view('help.missing', $workspace, $page, ['ways' => HelpLinks::ways($workspace)], 404);
        });
    }

    /** De quién es la clave. Un enlace ya compartido sigue sirviendo aunque el negocio desconecte su sitio; de uno cerrado no se dice nada. */
    private function business(string $key): ?Workspace
    {
        $id = str_starts_with($key, 'pk_') ? ($this->sites->byPublicKey($key)[0] ?? null)?->workspace_id : PrefixedId::decode(Workspace::ID_PREFIX, $key);
        $workspace = $id !== null ? Workspace::query()->find($id) : null;

        return $workspace !== null && ! WorkspaceClosure::isClosed($workspace) ? $workspace : null;
    }

    private function gone(Workspace $workspace, HelpContext $page): Response
    {
        return $this->view('help.gone', $workspace, $page, ['topics' => $this->topics($workspace)], 404);
    }

    /**
     * Los temas que tienen algo, en el orden del negocio; «Otras preguntas», al final.
     *
     * @return list<array{key: string, name: string, count: int, rows: list<Row>}>
     */
    private function topics(Workspace $workspace, ?int $each = null): array
    {
        $byTopic = [];
        foreach (HelpCache::rows($workspace) as $row) {
            $byTopic[$row['topic'] ?? HelpTopics::OTHER][] = $row;
        }
        $out = [];
        foreach (HelpSettings::topics($workspace) + [HelpTopics::OTHER => (string) __('Otras preguntas')] as $key => $name) {
            $rows = $byTopic[$key] ?? [];
            if ($rows !== []) {
                $out[] = ['key' => (string) $key, 'name' => $name, 'count' => count($rows), 'rows' => array_slice($rows, 0, $each)];
            }
        }

        return $out;
    }

    /** Una persona que abrió la página: ni un robot, ni WhatsApp armando la vista de un enlace, ni el navegador adelantándose a cargarla. */
    private static function isPerson(Request $request): bool
    {
        return ! $request->isMethod('HEAD') && preg_match('~^(?:Mozilla|Opera)/~', (string) $request->userAgent()) === 1 && ! BotSignals::automated($request) && ! str_contains(strtolower($request->header('Sec-Purpose', '').$request->header('Purpose', '')), 'prefetch');
    }

    /** @param array<string, mixed> $data */
    private function view(string $view, ?Workspace $workspace, HelpContext $page, array $data, int $status = 200, bool $index = false): Response
    {
        $settings = $workspace !== null ? HelpSettings::for($workspace) : HelpSettings::defaults();
        $brand = $workspace !== null ? $this->branding->for($workspace) : null;
        $name = $workspace !== null ? BusinessProfile::for($workspace)['name'] ?: $workspace->name : 'Imagina Growth';
        $logo = $workspace !== null ? BusinessProfile::logo($workspace) : '';
        // En Google solo si el negocio lo eligió, nunca una búsqueda ni la vista previa.
        $index = $index && $settings['index'] && $settings['on'] && ! $page->preview && $status === 200;
        $nonce = Str::random(24);
        $response = response()->view($view, $data + [
            'page' => $page,
            'lang' => PublicBooking::lang($workspace),
            'business' => $name,
            'logo' => str_starts_with($logo, 'https://') ? $logo : null,
            'site' => $workspace !== null ? BookingSettings::site($workspace)?->url : null,
            'title' => $settings['title'] ?? ($workspace !== null ? HelpPagePreview::title($workspace) : ''),
            'intro' => $settings['intro'],
            'theme' => HelpTheme::for(PublicBooking::accent($workspace, $brand?->primaryColor)),
            'ways' => $workspace !== null ? HelpLinks::ways($workspace, $page->query) : [],
            'contact' => $workspace !== null ? HelpLinks::contact($workspace) : null,
            'canonical' => $index && $workspace !== null ? HelpLinks::page($workspace).($data['path'] ?? '') : null,
            'poweredBy' => $brand !== null ? $brand->name : 'Imagina Growth',
            'indexable' => $index,
            'nonce' => $nonce,
            'number' => fn (int $n): string => MoneyText::points($n, app()->getLocale()),
        ], $status);

        return $response->withHeaders([
            'Cache-Control' => 'no-cache, private',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "default-src 'none'; style-src 'nonce-{$nonce}'; img-src https:; form-action 'self'; base-uri 'none'; frame-ancestors 'self'",
        ] + ($index ? [] : ['X-Robots-Tag' => 'noindex']));
    }
}
