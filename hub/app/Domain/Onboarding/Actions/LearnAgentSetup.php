<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Actions;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Knowledge\Extractors\HtmlExtractor;
use App\Domain\Knowledge\Support\SitemapReader;
use App\Domain\Knowledge\Support\WebFetcher;
use App\Domain\Messaging\Models\Message;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Throwable;

/**
 * «Tu agente aprende» (0.15.0, docs/diseno/enfoque-v3.md §5): lee las páginas de la web conectada (su sitemap) y las
 * conversaciones de WhatsApp que ya hubo, y propone la ficha del agente (`AgentSettings::PROFILE_KEYS`) y preguntas
 * frecuentes con su respuesta. Función de IA `agent_setup` (grupo principal, salida estructurada).
 *
 * - Nada se guarda aquí: es una propuesta que la persona revisa, cambia y aprueba (ApplyAgentSetup).
 * - Los chats van sin datos de los clientes (`PiiScrubber`) y solo lo que escribió el negocio cuenta como respuesta.
 * - Toda cifra de la propuesta debe estar en lo que leyó (`NumberValidator`); si no, esa parte se descarta y queda como
 *   pregunta para después. Un correo o un teléfono solo pasa si está en la web (el contacto del negocio).
 * - Lo que no encontró de los temas principales queda como pregunta (`onboarding.agent_ask.*`).
 * - Sin IA (apagada, sin cupo o sin plan), responde `unavailable` con esas mismas preguntas.
 */
final class LearnAgentSetup
{
    public const FEATURE = 'agent_setup';

    public const MAX_PAGES = 6;

    public const MAX_EXCHANGES = 30;

    public const PAGE_WORDS = 1200;

    public const HISTORY_DAYS = 180;

    public const MAX_FAQS = 12;

    public const MAX_QUESTIONS = 6;

    /** Partes de la ficha que propone (las demás las escribe la persona si quiere). */
    public const KEYS = ['about', 'offer', 'shipping', 'hours', 'contact', 'payment_methods', 'returns'];

    /** Palabras de las URL y los títulos de las páginas que más dicen del negocio, en orden. */
    private const PAGE_HINTS = ['nosotros', 'quienes', 'about', 'envio', 'shipping', 'pago', 'payment', 'contacto', 'contact', 'pregunta', 'faq', 'ayuda',
        'horario', 'devoluc', 'cambio', 'garantia', 'servicio', 'precio', 'tarifa', 'politica', 'terminos'];

    private const EMAIL = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';

    private const PHONE = '/\+?\d[\d\s().\-]{6,}\d/u';

    public function __construct(
        private readonly AiGateway $ai,
        private readonly NumberValidator $numbers,
        private readonly SitemapReader $sitemap,
        private readonly WebFetcher $fetcher,
        private readonly HtmlExtractor $html,
    ) {}

    /**
     * @return array{status: string, reason?: string, profile: array<string, string>, faqs: list<array{question: string, answer: string, source: string}>,
     *     questions: list<array{text: string, key: string|null}>, sources: array{pages: int, chats: int}}
     */
    public function handle(Workspace $workspace): array
    {
        $settings = AgentSettings::current($workspace->id);
        $pages = $this->pages();
        $chats = $this->chats();
        $sources = ['pages' => count($pages), 'chats' => count($chats)];
        $base = ['profile' => [], 'faqs' => [], 'sources' => $sources];
        if ($pages === [] && $chats === []) {
            return ['status' => 'ready', 'questions' => $this->questions($workspace, $settings, [], [])] + $base;
        }
        if (! $this->ai->available($workspace->id)) {
            return ['status' => 'unavailable', 'reason' => 'disabled', 'questions' => $this->questions($workspace, $settings, [], [])] + $base;
        }
        try {
            $result = $this->ai->generate(AiRequest::ask($workspace->id, self::FEATURE, self::system(), self::prompt($workspace, $pages, $chats), self::schema()));
        } catch (AiUnavailable $e) {
            return ['status' => 'unavailable', 'reason' => $e->reason, 'questions' => $this->questions($workspace, $settings, [], [])] + $base;
        }
        $json = $result->json;
        if ($result->refused() || ! is_array($json)) {
            return ['status' => 'failed', 'reason' => 'invalid', 'questions' => $this->questions($workspace, $settings, [], [])] + $base;
        }

        $pageText = implode("\n", array_column($pages, 'text'));
        $businessText = implode("\n", array_column($chats, 'business'));
        $facts = [$pageText, $businessText];
        $profile = [];
        foreach (self::KEYS as $key) {
            $text = self::clean((string) ($json['ficha'][$key] ?? ''), 1200);
            if ($text !== '' && $this->trusted($text, $facts, $pageText)) {
                $profile[$key] = $text;
            }
        }
        $faqs = [];
        $seen = [];
        foreach (array_slice((array) ($json['preguntas_frecuentes'] ?? []), 0, self::MAX_FAQS * 2) as $faq) {
            $question = self::clean((string) ($faq['pregunta'] ?? ''), 300);
            $answer = self::clean((string) ($faq['respuesta'] ?? ''), 1000);
            $norm = mb_strtolower($question);
            if ($question === '' || $answer === '' || isset($seen[$norm]) || PiiScrubber::scrub($question) !== $question || ! $this->trusted($answer, $facts, $pageText)) {
                continue;
            }
            $seen[$norm] = true;
            $faqs[] = ['question' => $question, 'answer' => $answer, 'source' => ($faq['fuente'] ?? '') === 'chats' ? 'chats' : 'web'];
            if (count($faqs) >= self::MAX_FAQS) {
                break;
            }
        }
        $unknown = [];
        foreach ((array) ($json['no_sabe'] ?? []) as $q) {
            $q = self::clean((string) $q, 200);
            if ($q !== '' && PiiScrubber::scrub($q) === $q) {
                $unknown[] = $q;
            }
        }

        return ['status' => 'ready', 'profile' => $profile, 'faqs' => $faqs, 'questions' => $this->questions($workspace, $settings, $profile, $unknown), 'sources' => $sources];
    }

    /**
     * Lo que no sabe: los temas principales que no encontró (ni están en la ficha) y lo que el modelo dijo que no sabe.
     *
     * @param  array<string, string>  $profile
     * @param  list<string>  $unknown
     * @return list<array{text: string, key: string|null}>
     */
    private function questions(Workspace $workspace, AgentSettings $settings, array $profile, array $unknown): array
    {
        $type = WorkspaceOnboarding::query()->value('business_type');
        $topics = HomeConversations::PROFILE_TOPICS[$type === 'services' ? 'services' : 'store'];
        $current = $settings->profileTexts();
        $out = [];
        foreach ($topics as $key) {
            if (trim((string) ($profile[$key] ?? '')) === '' && trim((string) ($current[$key] ?? '')) === '') {
                $out[] = ['text' => (string) __("onboarding.agent_ask.{$key}"), 'key' => $key];
            }
        }
        foreach ($unknown as $text) {
            $out[] = ['text' => $text, 'key' => null];
        }
        $seen = [];

        return array_slice(array_values(array_filter($out, function (array $q) use (&$seen): bool {
            $norm = mb_strtolower($q['text']);
            if (isset($seen[$norm])) {
                return false;
            }
            $seen[$norm] = true;

            return true;
        })), 0, self::MAX_QUESTIONS);
    }

    /**
     * Sus cifras están en lo que leyó y, si trae un correo o un teléfono, está en la web (el contacto del negocio, no
     * el de un cliente).
     *
     * @param  list<string>  $facts
     */
    private function trusted(string $text, array $facts, string $pageText): bool
    {
        if (! $this->numbers->exact($text, $facts)->ok()) {
            return false;
        }
        if (PiiScrubber::scrub($text) === $text) {
            return true;
        }
        preg_match_all(self::EMAIL, $text, $emails);
        foreach ($emails[0] as $email) {
            if (mb_stripos($pageText, $email) === false) {
                return false;
            }
        }
        $pageDigits = (string) preg_replace('/\D+/', '', $pageText);
        preg_match_all(self::PHONE, $text, $phones);
        foreach ($phones[0] as $phone) {
            $digits = (string) preg_replace('/\D+/', '', $phone);
            if (strlen($digits) >= 7 && ! str_contains($pageDigits, $digits)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Hasta `MAX_PAGES` páginas de la web conectada: la principal y las que más dicen del negocio según su sitemap.
     *
     * @return list<array{url: string, title: string, text: string}>
     */
    private function pages(): array
    {
        $site = Site::query()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('created_at')->first();
        $root = is_string($site?->url) ? rtrim($site->url, '/') : '';
        if ($root === '') {
            return [];
        }
        try {
            $listed = $this->sitemap->find($root, $site?->rest_url)->pages;
        } catch (Throwable) {
            $listed = [];
        }
        $scored = [];
        foreach ($listed as $i => $page) {
            $haystack = mb_strtolower($page['url'].' '.$page['title']);
            $score = 0;
            foreach (self::PAGE_HINTS as $rank => $hint) {
                if (str_contains($haystack, $hint)) {
                    $score = max($score, 100 - $rank);
                }
            }
            if ($score > 0) {
                $scored[] = ['url' => $page['url'], 'score' => $score, 'i' => $i];
            }
        }
        usort($scored, fn (array $a, array $b) => [$b['score'], $a['i']] <=> [$a['score'], $b['i']]);
        $urls = array_values(array_unique([$root.'/', ...array_column($scored, 'url')]));
        $out = [];
        foreach (array_slice($urls, 0, self::MAX_PAGES + 2) as $url) {
            try {
                $page = $this->fetcher->get($url);
                $extracted = $this->html->extract($page['body']);
            } catch (Throwable) {
                continue;
            }
            $text = UntrustedText::safe(implode("\n", array_map(fn (array $b) => $b['text'], $extracted->blocks)));
            $words = preg_split('/\s+/u', trim($text)) ?: [];
            if (count($words) < 15) {
                continue;
            }
            $out[] = ['url' => $url, 'title' => UntrustedText::line((string) ($extracted->title ?? ''), 200), 'text' => implode(' ', array_slice($words, 0, self::PAGE_WORDS))];
            if (count($out) >= self::MAX_PAGES) {
                break;
            }
        }

        return $out;
    }

    /**
     * Pares «el cliente preguntó / el negocio respondió» de los chats de los últimos 180 días (lo escrito por una
     * persona del negocio, también desde la app del celular o el historial importado), sin datos de los clientes ni de
     * familiares, amigos o equipo.
     *
     * @return list<array{customer: string, business: string}>
     */
    private function chats(): array
    {
        $messages = Message::query()->whereNotNull('conversation_id')->where('created_at', '>=', now()->subDays(self::HISTORY_DAYS))
            ->whereIn('channel', ['whatsapp', 'messenger', 'instagram'])
            ->where(fn ($q) => $q->where('direction', 'in')->orWhereIn('source_type', ['inbox', 'business_app', 'history']))
            ->whereNotIn('contact_id', ContactRelationship::nonBusinessIds())
            ->orderByDesc('id')->limit(600)->get(['id', 'conversation_id', 'direction', 'source_type', 'payload'])
            ->sortBy('id')->groupBy('conversation_id');
        $out = [];
        foreach ($messages as $thread) {
            $question = null;
            foreach ($thread as $m) {
                $text = trim((string) (($m->payload ?? [])['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                if ($m->direction === 'in') {
                    $question = $question === null ? $text : $question.' '.$text;
                } elseif ($question !== null) {
                    $out[] = ['customer' => self::clean((string) PiiScrubber::scrub($question), 300), 'business' => self::clean((string) PiiScrubber::scrub($text), 400)];
                    $question = null;
                }
            }
        }

        return array_slice(array_reverse($out), 0, self::MAX_EXCHANGES);
    }

    /**
     * @param  list<array{url: string, title: string, text: string}>  $pages
     * @param  list<array{customer: string, business: string}>  $chats
     */
    private static function prompt(Workspace $workspace, array $pages, array $chats): string
    {
        $lines = ['Negocio: '.$workspace->name.' ('.($workspace->country ?: 'CO').', '.($workspace->currency ?: 'COP').')', ''];
        foreach ($pages as $i => $page) {
            $lines[] = '[p'.($i + 1).'] '.$page['url'].($page['title'] !== '' ? ' — '.$page['title'] : '');
            $lines[] = $page['text'];
            $lines[] = '';
        }
        foreach ($chats as $i => $chat) {
            $lines[] = '[c'.($i + 1).'] Cliente: '.$chat['customer'];
            $lines[] = '       Negocio: '.$chat['business'];
        }

        return implode("\n", $lines);
    }

    public static function system(): string
    {
        return 'Preparas la ficha y las preguntas frecuentes del asistente de WhatsApp de un negocio de Latinoamérica, '
            .'leyendo las páginas de su web ([p1], [p2]…) y conversaciones reales de WhatsApp ([c1], [c2]…, sin datos de los clientes). '
            .'Escribe en español neutro, en segunda persona del negocio hacia el cliente, claro y corto. '
            .'ficha: about (qué es el negocio, 2 o 3 frases), offer (qué vende o qué servicios da), shipping (envíos: a dónde, costo y tiempo), '
            .'hours (horario), contact (dirección o ciudad, cómo llegar o si es solo en línea), payment_methods (medios de pago), returns (cambios y devoluciones). '
            .'Usa solo lo que está escrito en las páginas o en lo que respondió el negocio en los chats. Si un tema no aparece, déjalo vacío: nunca lo inventes. '
            .'Nunca escribas precios, plazos, porcentajes ni cifras que no estén escritas tal cual. Nunca copies nombres, teléfonos ni correos de clientes. '
            .'preguntas_frecuentes: hasta '.self::MAX_FAQS.' preguntas que los clientes hacen de verdad (sobre todo las de los chats), con la respuesta que dio el negocio o que está en la web; '
            .'fuente: chats o web. no_sabe: hasta 4 preguntas cortas al dueño sobre lo que los clientes preguntan y no encontraste respondido.';
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $ficha = [];
        foreach (self::KEYS as $key) {
            $ficha[$key] = ['type' => 'string'];
        }

        return [
            'type' => 'object',
            'properties' => [
                'ficha' => ['type' => 'object', 'properties' => $ficha, 'required' => self::KEYS, 'additionalProperties' => false],
                'preguntas_frecuentes' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['pregunta' => ['type' => 'string'], 'respuesta' => ['type' => 'string'], 'fuente' => ['type' => 'string', 'enum' => ['web', 'chats']]],
                    'required' => ['pregunta', 'respuesta', 'fuente'],
                    'additionalProperties' => false,
                ]],
                'no_sabe' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['ficha', 'preguntas_frecuentes', 'no_sabe'],
            'additionalProperties' => false,
        ];
    }

    private static function clean(string $text, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/[ \t]+/u', ' ', $text)), 0, $max);
    }
}
