<?php

declare(strict_types=1);

namespace App\Domain\Surveys\Http;

use App\Domain\Identity\SiteToken;
use App\Domain\Loyalty\Support\Storefront;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\PublicSite;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Recommendations\Support\StoreTheme;
use App\Domain\Referrals\Support\ThanksInvite;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Web\WebVisits;
use App\Domain\Surveys\Actions\HdyhauSurvey;
use App\Domain\Surveys\Actions\RecordSurveyAnswer;
use App\Domain\Surveys\Models\SurveyDefinition;
use App\Domain\Surveys\Models\SurveyResponse;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Http\SiteResolver;
use App\Support\Ids\PrefixedId;
use App\Support\Net\ClientIp;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Endpoints públicos de widgets (api-connector.md §8). Sin sesión ni firma:
 * el sitio se identifica con su clave pública y las respuestas, con el token
 * del pedido que imprimió el plugin.
 */
final class PublicWidgetsController
{
    public function __construct(private readonly SiteResolver $sites, private readonly CurrentWorkspace $current, private readonly WebVisits $visits) {}

    /** GET /p/{publicKey}/widgets.json?page_type=&path= (§8.1 y, desde la Fase 3, los widgets de M12 de §8.3) */
    public function widgets(Request $request, string $publicKey, HdyhauSurvey $hdyhau, PublicWidgetConfig $onsite, ThanksInvite $invite): JsonResponse
    {
        [$site, $workspace] = $this->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['widgets' => []], 404);
        }

        // Cada página del sitio lo pide: el mismo tope por IP que visitor.json (0.42.0). La IP no se guarda en claro.
        if (PublicSite::tooMany('widgets', $request, null, 240, 0)) {
            return response()->json(['widgets' => [], 'error' => 'rate_limited'], 429)
                ->withHeaders($this->cors($request, $site) + ['Cache-Control' => 'private, no-store']);
        }
        // Con la línea de código, pedirlos es que alguien abrió la web (0.95.0): la conecta, o pregunta si esa dirección también es suya.
        $this->visits->from($request, $site);
        $pageType = self::pageType($request->query('page_type'));
        $path = is_string($request->query('path')) ? mb_substr((string) $request->query('path'), 0, 500) : null;
        // R11: la misma respuesta por sitio, tipo de página y ruta durante 5 min; guardar un widget la renueva. La ruta
        // solo separa la caché según las reglas de página de los widgets (WidgetsCache::pathKey).
        $payload = WidgetsCache::remember($site, $pageType, $path, fn (): array => $this->current->run($workspace, function () use ($hdyhau, $onsite, $invite, $workspace, $site, $pageType, $path): array {
            $widgets = [];
            $referral = null;
            if ($pageType === 'thankyou' && $site->can(SiteCapabilities::ORDERS)) {
                $survey = $hdyhau->for($workspace);
                if ($survey->status === 'active') {
                    $q = $survey->questions;
                    $widgets[] = [
                        'id' => $survey->publicId(), 'kind' => 'hdyhau_survey', 'slot' => 'thankyou',
                        'title' => $q['title'] ?? '', 'question' => $q['question'] ?? '', 'options' => $q['options'] ?? [],
                        'allow_other' => (bool) ($q['allow_other'] ?? false), 'other_label' => $q['other_label'] ?? '', 'thanks' => $q['thanks'] ?? '',
                    ];
                }
                // W7: invitar a referir (las dos recompensas, iguales para todos; el enlace lo pide el navegador con el token del pedido).
                $referral = $invite->widget();
            }
            // M12: widgets activos del sitio para ese tipo de página y ruta (nunca en el checkout).
            foreach ($onsite->live($site, $pageType, $path) as $widget) {
                /** @var OnsiteWidget $widget */
                $widgets[] = $onsite->entry($workspace, $widget);
            }

            // Textos legales vigentes para los formularios que no son widgets («avísame»), el color de la marca para los
            // espacios de la tienda (W2, StoreTheme), el botón de recompensas (W6, Storefront) y la invitación a referir en
            // la página de gracias (W7, ThanksInvite) y los avisos del navegador (0.57.0, ShopperPush: la llave del sitio,
            // dónde preguntar y los textos de la tarjeta, con el plugin 0.1.20), estos cuatro si los hay y si en esa web funcionan (0.95.0).
            return ['widgets' => $widgets, 'consents' => $onsite->legalConsents($workspace)]
                + array_filter(['theme' => StoreTheme::for($workspace), 'rewards' => $site->can(SiteCapabilities::LOYALTY) ? Storefront::launcher() : null, 'referral' => $referral,
                    'push' => ShopperPush::widget($site, $workspace)]);
        }));

        return response()->json($payload)
            ->withHeaders($this->cors($request, $site) + ['Cache-Control' => 'public, max-age=300']);
    }

    /**
     * Solo los tipos de página que conoce el tracker (WidgetSchema::PAGE_TYPES y el checkout); cualquier otro valor es
     * «other», así nadie llena la caché con tipos inventados.
     */
    public static function pageType(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value === 'checkout' || in_array($value, WidgetSchema::PAGE_TYPES, true) ? $value : 'other';
    }

    /** POST /p/{publicKey}/surveys/{surveyId}/answers (text/plain con JSON) */
    public function answer(Request $request, string $publicKey, string $surveyId, RecordSurveyAnswer $record): JsonResponse
    {
        [$site, $workspace] = $this->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }
        $limiter = 'igr-survey:'.ClientIp::key($request);
        if (RateLimiter::tooManyAttempts($limiter, 30)) {
            return response()->json(['error' => 'rate_limited'], 429);
        }
        RateLimiter::hit($limiter, 60);
        $cors = $this->cors($request, $site);

        $body = json_decode($request->getContent(), true);
        $token = SiteToken::verify($site, is_array($body) && is_string($body['order_token'] ?? null) ? $body['order_token'] : null);
        $orderId = is_array($token) && is_string($token['order'] ?? null) ? $token['order'] : null;
        if (! is_array($body) || $orderId === null) {
            return response()->json(['error' => 'invalid_token'], 422)->withHeaders($cors);
        }

        return $this->current->run($workspace, function () use ($workspace, $site, $surveyId, $body, $orderId, $record, $cors): JsonResponse {
            $id = PrefixedId::decode(SurveyDefinition::ID_PREFIX, $surveyId);
            $survey = $id === null ? null : SurveyDefinition::query()->find($id);
            $answer = is_string($body['answer'] ?? null) ? $body['answer'] : '';
            $allowOther = (bool) ($survey?->questions['allow_other'] ?? false);
            $isOther = $answer === 'otro' && $allowOther;
            if ($survey === null || $survey->status !== 'active' || (! $isOther && ! in_array($answer, $survey->optionKeys(), true))) {
                return response()->json(['error' => 'invalid_answer'], 422)->withHeaders($cors);
            }
            $other = $isOther && is_string($body['other'] ?? null) ? mb_substr(trim($body['other']), 0, 300) : null;
            $anonymous = is_string($body['anonymous_id'] ?? null) ? mb_substr($body['anonymous_id'], 0, 128) : null;

            if (SurveyResponse::query()->where('survey_id', $survey->id)->where('site_id', $site->id)->where('external_order_id', $orderId)->exists()) {
                return response()->json(['error' => 'already_answered'], 409)->withHeaders($cors);
            }
            try {
                $record->handle($workspace, $site, $survey, $orderId, $answer, $other, $anonymous);
            } catch (UniqueConstraintViolationException) {
                return response()->json(['error' => 'already_answered'], 409)->withHeaders($cors);
            }

            return response()->json(['ok' => true], 202)->withHeaders($cors);
        });
    }

    public function preflight(Request $request, string $publicKey): Response
    {
        [$site] = $this->resolve($publicKey) ?? [null];

        return response('', 204)->withHeaders(($site !== null ? $this->cors($request, $site) : []) + ['Access-Control-Max-Age' => '86400']);
    }

    /** @return array{0: Site, 1: Workspace}|null */
    private function resolve(string $publicKey): ?array
    {
        $resolved = $this->sites->byPublicKey($publicKey);
        if ($resolved === null || ! $resolved[0]->answers()) {
            return null;
        }
        $workspace = Workspace::query()->find($resolved[0]->workspace_id);

        return $workspace === null ? null : [$resolved[0], $workspace];
    }

    /** @return array<string, string> */
    private function cors(Request $request, Site $site): array
    {
        $origin = (string) $request->header('Origin');
        $host = parse_url($origin, PHP_URL_HOST);
        $allowed = is_string($host) && in_array(strtolower($host), array_map('strtolower', $site->domains ?? []), true);

        return ($allowed ? ['Access-Control-Allow-Origin' => $origin] : []) + [
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type',
            'Vary' => 'Origin',
        ];
    }
}
