<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Public;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\ChatToken;
use App\Domain\Messaging\WebChat\WebChat;
use App\Domain\Messaging\WebChat\WebChatAccounts;
use App\Domain\Messaging\WebChat\WebChatGuard;
use App\Domain\Onsite\Support\PublicSite;
use App\Domain\Sites\Models\Site;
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

    /** GET /p/{publicKey}/chat/messages?t=&after=&seen=1&v= (y, opcionales, page_url y page_title; `v=2` 0.26.0, `v=3` 0.32.0) */
    public function poll(Request $request, string $publicKey): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }
        $headers = self::headers($request, $site);
        $token = ChatToken::verify($site, $request->query('t'));
        $wait = PublicSite::wait('chat_poll', $request, $token['aid'] ?? null, 120, 40);
        if ($wait !== null) {
            return PublicLimit::response($wait, [], $headers);
        }
        $after = $request->query('after');
        $page = is_string($request->query('page_url')) ? WebChat::page(['url' => $request->query('page_url'), 'title' => $request->query('page_title')]) : null;
        $body = $this->current->run($workspace, fn () => $this->chat->poll($workspace, $site, self::conversation($site, $token), is_string($after) && $after !== '' ? $after : null,
            $request->query('seen') === '1', $page, in_array($request->query('v'), ['2', '3'], true), $request->query('v') === '3'));

        return $body === null
            ? response()->json(['error' => 'chat_expired'], 401)->withHeaders($headers)
            : response()->json($body)->withHeaders($headers);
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
        return PublicSite::cors($request, $site) + ['Cache-Control' => 'no-store, private'];
    }
}
