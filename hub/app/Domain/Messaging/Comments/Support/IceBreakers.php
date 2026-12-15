<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Las preguntas sugeridas de Messenger e Instagram (0.53.0, «ice breakers»): hasta `MAX` preguntas que la persona ve al
 * abrir el chat por primera vez. Tocar una llega a la bandeja como un toque de botón con el texto de la pregunta
 * (`MetaSocialDriver` lee el `postback`), así el agente con IA la responde como cualquier mensaje. Con el token de la
 * página guardado en la cuenta (`Authorization: Bearer`, nunca en la URL ni en el log) **[verificar]** con la app real:
 *
 * - Leer: `GET /{page-id}/messenger_profile?fields=ice_breakers` (Instagram con `platform=instagram`).
 * - Guardar: `POST /{page-id}/messenger_profile {ice_breakers: [{call_to_actions: [{question, payload}], locale: default}]}`.
 * - Quitar todas: `DELETE /{page-id}/messenger_profile {fields: [ice_breakers]}`.
 */
final class IceBreakers
{
    public const MAX = 4;

    public const QUESTION_MAX = 80;

    public const PAYLOAD_PREFIX = 'igr_ib_';

    /** @return list<string> las preguntas guardadas en Meta */
    public function read(ChannelAccount $account): array
    {
        $response = $this->call($account, 'get', ['fields' => 'ice_breakers']);
        $out = [];
        foreach ((array) $response->json('data.0.ice_breakers', []) as $group) {
            $actions = is_array($group) && isset($group['call_to_actions']) ? (array) $group['call_to_actions'] : (is_array($group) ? [$group] : []);
            foreach ($actions as $action) {
                if (is_array($action) && is_string($action['question'] ?? null)) {
                    $out[] = $action['question'];
                }
            }
        }

        return array_slice(self::normalize($out), 0, self::MAX);
    }

    /**
     * @param  list<string>  $questions  ya normalizadas; vacío las quita
     */
    public function save(ChannelAccount $account, array $questions): void
    {
        if ($questions === []) {
            $this->call($account, 'delete', ['fields' => ['ice_breakers']]);

            return;
        }
        $actions = [];
        foreach (array_values($questions) as $i => $question) {
            $actions[] = ['question' => $question, 'payload' => self::PAYLOAD_PREFIX.($i + 1)];
        }
        $this->call($account, 'post', ['ice_breakers' => [['call_to_actions' => $actions, 'locale' => 'default']]]);
    }

    /**
     * Sin vacías ni repetidas (sin importar mayúsculas), recortadas y hasta `MAX`.
     *
     * @param  array<mixed>  $questions
     * @return list<string>
     */
    public static function normalize(array $questions): array
    {
        $out = [];
        $seen = [];
        foreach ($questions as $question) {
            $text = is_string($question) ? trim((string) preg_replace('/\s+/u', ' ', $question)) : '';
            $key = mb_strtolower($text);
            if ($text === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = mb_substr($text, 0, self::QUESTION_MAX);
            if (count($out) === self::MAX) {
                break;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $body */
    private function call(ChannelAccount $account, string $method, array $body): Response
    {
        $pageId = $account->credential('page_id');
        $token = $account->credential('page_access_token');
        if ($pageId === null || $token === null) {
            throw new CommentActionFailed(__('Falta la página o el token en la cuenta. Vuelve a conectarla en Conexiones.'));
        }
        $url = rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/'.$pageId.'/messenger_profile';
        $platform = $account->provider === 'meta_instagram' ? ['platform' => 'instagram'] : [];
        try {
            $request = Http::withToken($token)->timeout(15)->acceptJson();
            $response = match ($method) {
                'get' => $request->get($url, $body + $platform),
                'delete' => $request->delete($url.($platform !== [] ? '?platform=instagram' : ''), $body),
                default => $request->post($url.($platform !== [] ? '?platform=instagram' : ''), $body),
            };
        } catch (ConnectionException) {
            throw new CommentActionFailed(__('No pudimos comunicarnos con Meta. Vuelve a intentarlo en unos minutos.'));
        }
        if (! $response->successful()) {
            $message = $response->json('error.message');
            throw new CommentActionFailed(is_string($message) && $message !== '' ? mb_substr($message, 0, 300) : __('Meta respondió :status', ['status' => $response->status()]));
        }

        return $response;
    }
}
