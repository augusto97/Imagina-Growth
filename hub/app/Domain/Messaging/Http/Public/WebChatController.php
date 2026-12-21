<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Public;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\ChatToken;
use App\Domain\Messaging\WebChat\WebChat;
use App\Domain\Messaging\WebChat\WebChatAccounts;
use App\Domain\Messaging\WebChat\WebChatGuard;
use App\Domain\Messaging\WebChat\WebChatLive;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\Messaging\WebChat\WebChatPulse;
use App\Domain\Onsite\Support\PublicSite;
use App\Domain\Sites\Models\Site;
use App\Support\Ids\PrefixedId;
use App\Support\Net\BotSignals;
use App\Support\Net\ClientIp;
use App\Support\Net\PublicLimit;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chat de la web, navegador → hub (docs/diseno/chat-web.md §4 y §7.4): enviar, consultar, dejar el WhatsApp o el correo
 * y calificar la atención al cerrar.
 * Como los de captación (api-connector.md §8.3): sin sesión, CSRF ni firma, por la clave pública del sitio, CORS solo de
 * sus dominios, `POST` en `text/plain` con JSON y límites por IP (con hash) y por navegador. Nada de esto se guarda en
 * caché (`no-store`). Lo único que deja leer una conversación es su `chat_token`.
 */
final class WebChatController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly PublicSite $sites, private readonly CurrentWorkspace $current, private readonly WebChat $chat) {}

    /** POST /p/{publicKey}/chat/messages */
    public function send(Request $request, string $publicKey): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }
        $headers = self::headers($request, $site);
        // Señales de robot (0.67.0, B2): un navegador siempre manda el Origin de la tienda y su user agent.
        if (BotSignals::automated($request) || BotSignals::crossSite($request, $site->domains)) {
            return response()->json(['error' => 'forbidden', 'message' => __('No pudimos recibir tu mensaje desde aquí.')], 403)->withHeaders($headers);
        }
        $body = PublicSite::body($request);
        $aid = is_string($body['aid'] ?? null) ? mb_substr($body['aid'], 0, 64) : null;
        $network = ClientIp::key($request);
        $wait = WebChatGuard::message($network, $site, $aid);
        if ($wait !== null) {
            return PublicLimit::response($wait, [], $headers);
        }
        if ($body === null || BotSignals::trapped($body)) {
            return response()->json(['error' => 'invalid_request', 'message' => __('La solicitud no es válida.')], 422)->withHeaders($headers);
        }
        [$status, $payload] = $this->current->run($workspace, fn () => $this->chat->send($workspace, $site, $body, PublicSite::country($request), $network));
        if ($status === 429) {
            $headers['Retry-After'] = (string) max(1, (int) ($payload['retry_after'] ?? 60));
        }

        return response()->json($payload, $status)->withHeaders($headers);
    }

    /**
     * GET /p/{publicKey}/chat/messages?t=&after=&seen=1&v=&live=1 (y, opcionales, page_url y page_title; `v=2` 0.26.0,
     * `v=3` 0.32.0, `v=4` y `live` 0.72.0). Si la consulta es la misma de antes y no pasó nada, responde sin tocar la
     * base (`WebChatPulse`, chat-web.md §9).
     */
    public function poll(Request $request, string $publicKey): JsonResponse
    {
        $raw = $request->query('t');
        $after = is_string($request->query('after')) && $request->query('after') !== '' ? mb_substr($request->query('after'), 0, 64) : null;
        $version = in_array($request->query('v'), ['2', '3', '4'], true) ? (int) $request->query('v') : 1;
        $seen = $request->query('seen') === '1';
        $live = $version >= 4 && $request->query('live') === '1';
        $page = is_string($request->query('page_url')) ? WebChat::page(['url' => $request->query('page_url'), 'title' => $request->query('page_title')]) : null;
        $ask = implode('|', [$after ?? '', $version, (int) $seen, (int) $live]);

        $idle = WebChatPulse::recall($publicKey, $raw, $ask);
        if ($idle !== null) {
            $headers = PublicSite::corsFor($request, $idle['domains']) + self::NO_STORE;
            $wait = self::pollWait($request, $idle['aid']);
            if ($wait !== null) {
                return PublicLimit::response($wait, [], $headers);
            }
            WebChatPresence::seen($idle['ws'], $idle['cnv'], $page['url'] ?? null, $page['title'] ?? null, $page['type'] ?? null, $page['product_id'] ?? null, $live);

            return response()->json($this->chat->again($idle['body'], $idle['ws'], $idle['cnv'], $seen, $live, $request->getHttpHost()))->withHeaders($headers);
        }

        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }
        $headers = self::headers($request, $site);
        $token = ChatToken::verify($site, $raw);
        $wait = self::pollWait($request, $token['aid'] ?? null);
        if ($wait !== null) {
            return PublicLimit::response($wait, [], $headers);
        }
        $body = $this->current->run($workspace, function () use ($request, $workspace, $site, $token, $raw, $after, $seen, $page, $version, $live, $ask): ?array {
            $id = PrefixedId::decode(Conversation::ID_PREFIX, $token['cnv'] ?? null);
            // La marca se lee antes que la base: lo que cambie mientras tanto la hace distinta y no se guarda por error.
            $rev = $id !== null ? WebChatPulse::rev($workspace->id, $id) : '';
            $conversation = self::conversation($site, $token);
            if ($conversation === null || $token === null || ! is_string($raw)) {
                return null;
            }
            $body = $this->chat->poll($workspace, $site, $conversation, $after, $seen, $page, $version >= 2, $version >= 3, $live);
            if ($version >= 4) {
                $body['live'] = $live ? null : WebChatLive::url($conversation, $request->getHttpHost());
            }
            if ($body['messages'] === []) {
                WebChatPulse::remember($site, $raw, $token, $conversation, $rev, $ask, $body);
            }

            return $body;
        });

        return $body === null
            ? response()->json(['error' => 'chat_expired'], 401)->withHeaders($headers)
            : response()->json($body)->withHeaders($headers);
    }

    private static function pollWait(Request $request, ?string $anonymousId): ?int
    {
        return PublicSite::wait('chat_poll', $request, $anonymousId, 120, 40);
    }

    /** POST /p/{publicKey}/chat/contact */
    public function contact(Request $request, string $publicKey): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['ok' => false, 'error' => 'unknown_site'], 404);
        }
        $headers = self::headers($request, $site);
        if (BotSignals::automated($request) || BotSignals::crossSite($request, $site->domains)) {
            return response()->json(['ok' => false, 'error' => 'forbidden'], 403)->withHeaders($headers);
        }
        $body = PublicSite::body($request);
        $aid = is_string($body['aid'] ?? null) ? mb_substr($body['aid'], 0, 64) : null;
        $wait = PublicSite::wait('chat_contact', $request, $aid, 30, 8);
        if ($wait !== null) {
            return PublicLimit::response($wait, ['ok' => false], $headers);
        }
        if ($body === null || BotSignals::trapped($body)) {
            return response()->json(['ok' => false, 'error' => 'invalid_request', 'message' => __('La solicitud no es válida.')], 422)->withHeaders($headers);
        }
        [$status, $payload] = $this->current->run($workspace, function () use ($workspace, $site, $body, $request): array {
            $conversation = self::conversation($site, ChatToken::verify($site, $body['chat_token'] ?? null));
            if ($conversation === null) {
                return [401, ['ok' => false, 'error' => 'chat_expired']];
            }

            return $this->chat->contactDetails($workspace, $site, $conversation, $body, $request->ip(), mb_substr((string) $request->userAgent(), 0, 500));
        });

        return response()->json($payload, $status)->withHeaders($headers);
    }

    /** POST /p/{publicKey}/chat/rating (0.26.0, chat-web.md §7.4): «¿Cómo te atendimos?» al cerrar el chat. */
    public function rate(Request $request, string $publicKey): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['ok' => false, 'error' => 'unknown_site'], 404);
        }
        $headers = self::headers($request, $site);
        $body = PublicSite::body($request);
        $aid = is_string($body['aid'] ?? null) ? mb_substr($body['aid'], 0, 64) : null;
        $wait = PublicSite::wait('chat_rating', $request, $aid, 30, 8);
        if ($wait !== null) {
            return PublicLimit::response($wait, ['ok' => false], $headers);
        }
        if ($body === null) {
            return response()->json(['ok' => false, 'error' => 'invalid_request', 'message' => __('La solicitud no es válida.')], 422)->withHeaders($headers);
        }
        [$status, $payload] = $this->current->run($workspace, function () use ($workspace, $site, $body): array {
            $conversation = self::conversation($site, ChatToken::verify($site, $body['chat_token'] ?? null));

            return $conversation === null ? [401, ['ok' => false, 'error' => 'chat_expired']] : $this->chat->rate($workspace, $conversation, $body);
        });

        return response()->json($payload, $status)->withHeaders($headers);
    }

    /** @param  array{cnv: string, site: string, aid: string|null, exp: int}|null  $token */
    private static function conversation(Site $site, ?array $token): ?Conversation
    {
        $account = $token !== null ? WebChatAccounts::find($site) : null;

        return $account !== null && $token !== null ? WebChat::conversation($account, $token['cnv']) : null;
    }

    /** @return array<string, string> */
    private static function headers(Request $request, Site $site): array
    {
        return PublicSite::cors($request, $site) + self::NO_STORE;
    }
}
