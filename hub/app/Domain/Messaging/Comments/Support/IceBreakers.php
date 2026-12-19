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
 * - Leer: `GET /{page-id}/messenger_profile?fields=ice_breakers` (Instagram con `platform=instagram`). Meta responde en
 *   el formato nuevo (`data[] = {call_to_actions, locale}`) si se guardaron así, como las guarda Imagina Growth, o en el
 *   de antes (`data[0].ice_breakers`): se leen los dos (0.69.9, `questionsFrom`). Con varios idiomas, el `default`.
 * - Guardar: `POST /{page-id}/messenger_profile {ice_breakers: [{call_to_actions: [{question, payload}], locale: default}]}`.
 * - Quitar todas: `DELETE /{page-id}/messenger_profile {fields: [ice_breakers]}`, solo si Meta tiene alguna y se pudo
 *   leer: una lista que se vio vacía por un formato que no se entendió no borra las preguntas en vivo (0.69.9).
 */
final class IceBreakers
{
    public const MAX = 4;

    public const QUESTION_MAX = 80;

    public const PAYLOAD_PREFIX = 'igr_ib_';

    /**
     * Las preguntas guardadas en Meta. Si Meta responde algo que no es ninguno de sus dos formatos, falla en vez de
     * decir que no hay ninguna.
     *
     * @return list<string>
     */
    public function read(ChannelAccount $account): array
    {
        $response = $this->call($account, 'get', ['fields' => 'ice_breakers']);
        $data = array_values(array_filter((array) $response->json('data', []), 'is_array'));
        if ($data === []) {
            return [];
        }
        $questions = self::questionsFrom($data);
        if ($questions === null) {
            throw new CommentActionFailed(__('Meta respondió las preguntas sugeridas en un formato que no conocemos, así que no cambiamos nada. Revísalas en Meta Business Suite.'));
        }

        return array_slice(self::normalize($questions), 0, self::MAX);
    }

    /**
     * @param  list<string>  $questions  ya normalizadas; vacío las quita
     */
    public function save(ChannelAccount $account, array $questions): void
    {
        if ($questions === []) {
            // Solo si hay algo que quitar; si no se entiende lo que hay, `read` falla y no se borra nada.
            if ($this->read($account) !== []) {
                $this->call($account, 'delete', ['fields' => ['ice_breakers']]);
            }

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

    /**
     * Las preguntas de la respuesta de Meta en sus dos formatos: el nuevo, `data[] = {call_to_actions, locale}`, y el de
     * antes, `data[0].ice_breakers` (preguntas sueltas o grupos con `call_to_actions`). De varios idiomas, el `default`
     * (o el primero). Null si `data` no trae ninguno de los dos.
     *
     * @param  list<array<mixed>>  $data
     * @return list<string>|null
     */
    private static function questionsFrom(array $data): ?array
    {
        $groups = [];
        $known = false;
        foreach ($data as $entry) {
            if (is_array($entry['call_to_actions'] ?? null)) {
                $known = true;
                $groups[] = ['locale' => $entry['locale'] ?? null, 'actions' => $entry['call_to_actions']];
            } elseif (is_array($entry['ice_breakers'] ?? null)) {
                $known = true;
                $loose = [];
                foreach ($entry['ice_breakers'] as $item) {
                    if (is_array($item) && is_array($item['call_to_actions'] ?? null)) {
                        $groups[] = ['locale' => $item['locale'] ?? null, 'actions' => $item['call_to_actions']];
                    } elseif (is_array($item)) {
                        $loose[] = $item;
                    }
                }
                if ($loose !== []) {
                    $groups[] = ['locale' => null, 'actions' => $loose];
                }
            }
        }
        if (! $known) {
            return null;
        }
        $chosen = $groups[0] ?? null;
        foreach ($groups as $group) {
            if ($group['locale'] === 'default') {
                $chosen = $group;
                break;
            }
        }
        $out = [];
        foreach ($chosen !== null ? $chosen['actions'] : [] as $action) {
            if (is_array($action) && is_string($action['question'] ?? null)) {
                $out[] = $action['question'];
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
