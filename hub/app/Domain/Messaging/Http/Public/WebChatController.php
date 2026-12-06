<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Public;

use App\Domain\Inbox\Understanding\Voice\SynthesizedAudio;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\ChatToken;
use App\Domain\Messaging\WebChat\WebChat;
use App\Domain\Messaging\WebChat\WebChatAccounts;
use App\Domain\Messaging\WebChat\WebChatVoice;
use App\Domain\Onsite\Support\PublicSite;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Chat de la web, navegador → hub (docs/diseno/chat-web.md §4): enviar, consultar y dejar el WhatsApp o el correo.
 * Como los de captación (api-connector.md §8.3): sin sesión, CSRF ni firma, por la clave pública del sitio, CORS solo de
 * sus dominios, `POST` en `text/plain` con JSON y límites por IP (con hash) y por navegador. Nada de esto se guarda en
 * caché (`no-store`). Lo único que deja leer una conversación es su `chat_token`.
 */
final class WebChatController
{
    public function __construct(private readonly PublicSite $sites, private readonly CurrentWorkspace $current, private readonly WebChat $chat, private readonly WebChatVoice $voice) {}

    /** POST /p/{publicKey}/chat/messages */
    public function send(Request $request, string $publicKey): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }
        $headers = self::headers($request, $site);
        $body = PublicSite::body($request);
        $aid = is_string($body['aid'] ?? null) ? mb_substr($body['aid'], 0, 64) : null;
        if (PublicSite::tooMany('chat_send', $request, $aid, 20, 8)) {
            return response()->json(['error' => 'rate_limited'], 429)->withHeaders($headers);
        }
        if ($body === null) {
            return response()->json(['error' => 'invalid_request', 'message' => __('La solicitud no es válida.')], 422)->withHeaders($headers);
        }
        [$status, $payload] = $this->current->run($workspace, fn () => $this->chat->send($workspace, $site, $body, PublicSite::country($request)));

        return response()->json($payload, $status)->withHeaders($headers);
    }

    /** GET /p/{publicKey}/chat/messages?t=&after=&seen=1 (y, opcionales, page_url y page_title) */
    public function poll(Request $request, string $publicKey): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }
        $headers = self::headers($request, $site);
        $token = ChatToken::verify($site, $request->query('t'));
        if (PublicSite::tooMany('chat_poll', $request, $token['aid'] ?? null, 120, 40)) {
            return response()->json(['error' => 'rate_limited'], 429)->withHeaders($headers);
        }
        $after = $request->query('after');
        $page = is_string($request->query('page_url')) ? WebChat::page(['url' => $request->query('page_url'), 'title' => $request->query('page_title')]) : null;
        $body = $this->current->run($workspace, fn () => $this->chat->poll($workspace, $site, self::conversation($site, $token), is_string($after) && $after !== '' ? $after : null,
            $request->query('seen') === '1', $page));

        return $body === null
            ? response()->json(['error' => 'chat_expired'], 401)->withHeaders($headers)
            : response()->json($body)->withHeaders($headers);
    }

    /**
     * GET /p/{publicKey}/chat/messages/{messageId}/audio?t= (0.24.0, docs/diseno/voz.md §3.4): el audio de una respuesta
     * de la IA de esa conversación, en `m4a`. Lo pide el navegador al tocar «🔊 Escuchar» (no hay CORS: lo carga `Audio`).
     */
    public function audio(Request $request, string $publicKey, string $messageId): Response|JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }
        $headers = self::headers($request, $site);
        $token = ChatToken::verify($site, $request->query('t'));
        if (PublicSite::tooMany('chat_audio', $request, $token['aid'] ?? null, 60, 30)) {
            return response()->json(['error' => 'rate_limited'], 429)->withHeaders($headers);
        }
        $conversation = self::conversation($site, $token);
        if ($conversation === null) {
            return response()->json(['error' => 'chat_expired'], 401)->withHeaders($headers);
        }
        [$status, $audio] = $this->current->run($workspace, fn () => $this->voice->audio($workspace, $conversation, $messageId));
        if (! $audio instanceof SynthesizedAudio) {
            return response()->json(['error' => $audio], $status)->withHeaders($headers);
        }

        return response($audio->bytes, 200, ['Content-Type' => $audio->mime, 'Content-Length' => (string) strlen($audio->bytes),
            'X-Igr-Seconds' => (string) round($audio->seconds, 2)] + $headers)->header('Cache-Control', 'private, max-age='.(WebChatVoice::CACHE_HOURS * 3600));
    }

    /** POST /p/{publicKey}/chat/contact */
    public function contact(Request $request, string $publicKey): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['ok' => false, 'error' => 'unknown_site'], 404);
        }
        $headers = self::headers($request, $site);
        $body = PublicSite::body($request);
        $aid = is_string($body['aid'] ?? null) ? mb_substr($body['aid'], 0, 64) : null;
        if (PublicSite::tooMany('chat_contact', $request, $aid, 30, 8)) {
            return response()->json(['ok' => false, 'error' => 'rate_limited', 'message' => __('Demasiados intentos. Espera un momento e inténtalo de nuevo.')], 429)->withHeaders($headers);
        }
        if ($body === null) {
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
