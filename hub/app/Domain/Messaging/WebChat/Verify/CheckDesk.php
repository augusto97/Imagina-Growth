<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Messaging\WebChat\ChatToken;
use App\Domain\Messaging\WebChat\WebChatAccounts;
use App\Domain\Recommendations\Support\VisitorResolver;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;

/**
 * La tarjeta del chat de la web, del lado del hub (0.90.0, api-connector.md §8.4): lo que manda el navegador a `chat/check`,
 * `chat/check/code` y `chat/check/end`. Todas las respuestas traen `check`, lo que la tarjeta tiene que mostrar ahora.
 *
 * @phpstan-type Answer array{0: int, 1: array<string, mixed>}
 */
final class CheckDesk
{
    public function __construct(private readonly ChatChecks $checks, private readonly VisitorResolver $visitors) {}

    /**
     * Su correo o su WhatsApp (`to`) u otro código al mismo (`again`). Con la sesión de la tienda (`user_token`) entra sin código.
     *
     * @param  array<string, mixed>  $body
     * @return Answer
     */
    public function request(Workspace $workspace, Site $site, array $body, string $network): array
    {
        $account = WebChatAccounts::find($site);
        $token = ChatToken::verify($site, $body['chat_token'] ?? null);
        $pass = ChatPass::open($site, $account, $token);
        if ($pass === null || $account === null || $token === null) {
            return self::expired();
        }
        if (is_string($body['user_token'] ?? null)) {
            $person = ChatIdentity::required($workspace->id, $site->id) ? CheckPerson::live($this->visitors->fromToken($site, $body['user_token'])) : null;

            return $person === null ? [422, ['ok' => false, 'error' => 'invalid_session', 'check' => ChatChecks::state($workspace, $pass)]]
                : $this->entered($workspace, $site, $token, $this->checks->session($workspace, $account, $person, $pass));
        }

        return $this->checks->request($workspace, $pass, ($body['again'] ?? null) === true ? null : (string) (is_string($body['to'] ?? null) ? $body['to'] : ''), $network);
    }

    /**
     * El código. Si es, sigue con otro `chat_token`: el de antes ya no abre ese chat.
     *
     * @param  array<string, mixed>  $body
     * @return Answer
     */
    public function verify(Workspace $workspace, Site $site, array $body, string $network): array
    {
        $account = WebChatAccounts::find($site);
        $token = ChatToken::verify($site, $body['chat_token'] ?? null);
        $done = ChatPass::again($site, $account, $token, $body['client_id'] ?? null);
        if ($done !== null && $token !== null) {
            return $this->entered($workspace, $site, $token, $done);
        }
        $pass = ChatPass::open($site, $account, $token);
        if ($pass === null || $token === null) {
            return self::expired();
        }
        $code = CheckCode::clean($body['code'] ?? null);
        if ($code === null) {
            return [422, ['ok' => false, 'error' => 'invalid_code', 'message' => __('Escribe los seis números del código.'), 'check' => ChatChecks::state($workspace, $pass)]];
        }
        $wait = CheckRules::tries($workspace, $network);
        if ($wait !== null) {
            return [429, ['ok' => false, 'error' => 'rate_limited', 'message' => ChatChecks::waitText(), 'retry_after' => $wait, 'check' => ChatChecks::state($workspace, $pass)]];
        }
        $result = $this->checks->verify($workspace, $pass, $code);
        if ($result['pass'] === null) {
            return [422, ['ok' => false, 'error' => 'wrong_code', 'message' => ChatChecks::wrongCode($result['left']), 'check' => ChatChecks::state($workspace, $pass)]];
        }
        $result['pass']->remember($site, $token, $body['client_id'] ?? null);

        return $this->entered($workspace, $site, $token, $result['pass']);
    }

    /**
     * «Ahora no» (cierra la tarjeta y la conversación sigue) o, con `leave`, «Salir»: ese navegador empieza otro chat.
     *
     * @param  array<string, mixed>  $body
     * @return Answer
     */
    public function end(Workspace $workspace, Site $site, array $body): array
    {
        $pass = ChatPass::open($site, WebChatAccounts::find($site), ChatToken::verify($site, $body['chat_token'] ?? null));
        if ($pass === null) {
            return self::expired();
        }
        if (($body['leave'] ?? null) === true) {
            $this->checks->leave($workspace, $pass);

            return [200, ['ok' => true, 'check' => null]];
        }
        $this->checks->close($workspace, $pass);

        return [200, ['ok' => true, 'check' => ChatChecks::state($workspace, $pass)]];
    }

    /**
     * @param  array{cnv: string, site: string, aid: string|null, exp: int, chk: string|null}  $token
     * @return Answer
     */
    private function entered(Workspace $workspace, Site $site, array $token, ChatPass $pass): array
    {
        return [200, ['ok' => true, 'chat_token' => ChatToken::issue($site, $pass->chat->publicId(), $token['aid'], check: $pass->mark($pass->chat)), 'check' => ChatChecks::state($workspace, $pass)]];
    }

    /** @return Answer */
    private static function expired(): array
    {
        return [401, ['ok' => false, 'error' => 'chat_expired']];
    }
}
