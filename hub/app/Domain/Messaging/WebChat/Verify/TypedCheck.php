<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\Support\SecretText;
use App\Domain\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Support\Str;

/**
 * Lo mismo que la tarjeta, escrito en el mensaje (0.90.0, docs/diseno/conexiones-abiertas.md §6): su correo, su WhatsApp o el código. Se
 * mira solo mientras se le está pidiendo que compruebe quién es, y antes de guardar el mensaje: el código se tapa siempre y la IA no
 * recibe ni uno ni otro. Así también funciona en las tiendas con un plugin de antes, que no muestra la tarjeta: a esas se les contesta
 * con un mensaje.
 */
final class TypedCheck
{
    /** Lo que acompaña al correo o al código sin pedir nada más: «mi correo es …», «listo, es el …», «aquí está …, gracias». */
    private const ASIDE = '/(?<![\p{L}\p{N}])(?:es|este|esta|está|son|el|la|los|lo|mi|me|a|al|en|ya|s[ií]|ok|okey|okay|vale|bueno|hola|listo|gracias|por|favor|aqu[ií]|ah[ií]|tengo|lleg[oó]|sali[oó]|dice|c[oó]digo|clave|code'
        .'|correo|electr[oó]nico|e-?mail|mail|n[uú]mero|celular|cel|tel[eé]fono|tel|whatsapp|wpp|wasap)(?![\p{L}\p{N}])/iu';

    /** Seis números juntos, «482 913» o «482-913», que no son parte de un teléfono, un precio ni un número de pedido. */
    private const SIX = '(?<![\d#$])(?<!\d[\s\-])(\d{3}[\s\-]?\d{3})(?![\s\-]?\d)';

    private const WORDS = '/c[oó]digo|clave|\bcode\b/iu';

    public function __construct(private readonly ChatChecks $checks, private readonly AiServiceMessage $service) {}

    /**
     * @param  bool  $card  su chat muestra la tarjeta: lo que pasó se ve ahí y no hace falta escribirle
     * @param  Closure(Conversation, string): Message  $store  guarda en ese chat lo que escribió, ya tapado, sin despertar a nadie
     * @return array{pass: ChatPass, message: Message|null, text: string, error: string|null}|null null: un mensaje como cualquier otro.
     *                                                                                             Sin `message`, sigue su camino con `text` en el chat de `pass`
     */
    public function read(Workspace $workspace, ChatPass $pass, string $text, bool $card, ?string $network, Closure $store): ?array
    {
        $open = $pass->chat->isBlocked() ? null : ChatChecks::pending($pass->chat);
        if ($open === null || (! $pass->locked && ! ChatIdentity::asks($pass->chat))) {
            return null;
        }
        $code = $open->channel !== null ? self::code($text) : null;
        if ($code !== null) {
            return $this->tryCode($workspace, $pass, $code, $card, $network, $store);
        }
        $found = CheckAddress::in($workspace, $text);
        $alone = $found !== null && self::nothingElse($found['rest']);
        if ($found === null || (! $alone && ($open->to_bidx === $found['address']->bidx || ! in_array($found['address']->channel, CheckChannels::via($workspace), true)))) {
            return null;
        }
        [$status, $body] = $this->checks->request($workspace, $pass, $found['address']->value, $network);
        if (! $alone) {
            return null; // venía con una pregunta: la contesta el agente, y la tarjeta ya espera el código
        }

        return $this->answer($pass, $text, $status === 200 ? null : (string) ($body['message'] ?? ''), $card, $store, self::sentText($found['address']));
    }

    /**
     * @param  array{digits: string, masked: string, alone: bool, named: bool}  $code
     * @param  Closure(Conversation, string): Message  $store
     * @return array{pass: ChatPass, message: Message|null, text: string, error: string|null}|null
     */
    private function tryCode(Workspace $workspace, ChatPass $pass, array $code, bool $card, ?string $network, Closure $store): ?array
    {
        $message = null;
        $wait = CheckRules::tries($workspace, $network);
        $result = $wait !== null ? ['pass' => null, 'left' => 0] : $this->checks->verify($workspace, $pass, $code['digits'], function (Conversation $chat) use ($code, $card, $store, &$message): void {
            if ($code['alone']) {
                $message = $store($chat, $code['masked']);
            }
            if (! $card) {
                $this->say($chat, __('Listo, ya comprobamos que eres tú.'));
            }
        }, ! $code['alone']);
        if ($result['pass'] !== null) {
            return ['pass' => $result['pass'], 'message' => $message, 'text' => $code['masked'], 'error' => null];
        }
        $error = $wait !== null ? ChatChecks::waitText() : ChatChecks::wrongCode($result['left']);
        if ($code['alone']) {
            return $this->answer($pass, $code['masked'], $error, $card, $store);
        }

        // Venía con algo más: el agente lo contesta. Si es un código (uno que ya venció, por ejemplo) va tapado; si es otro número, el
        // de un pedido, sigue igual: ya contó como intento.
        return $code['named'] || ChatChecks::sent($pass->chat, $code['digits']) ? ['pass' => $pass, 'message' => null, 'text' => $code['masked'], 'error' => $error] : null;
    }

    /**
     * Guarda lo que escribió y, si su chat no muestra la tarjeta, le contesta qué sigue. En un chat que espera que lo compruebe otra
     * vez (`locked`) no se escribe nada: ese navegador todavía no entra.
     *
     * @param  Closure(Conversation, string): Message  $store
     * @return array{pass: ChatPass, message: Message|null, text: string, error: string|null}
     */
    private function answer(ChatPass $pass, string $text, ?string $error, bool $card, Closure $store, string $done = ''): array
    {
        $message = $pass->locked ? null : $store($pass->chat, $text);
        if ($message !== null && ! $card) {
            $this->say($pass->chat, $error ?? $done);
        }

        return ['pass' => $pass, 'message' => $message, 'text' => $text, 'error' => $error];
    }

    /** «Si tenemos ese correo…»: lo mismo exista o no. */
    private static function sentText(CheckAddress $address): string
    {
        $minutes = ['minutes' => CheckRules::get('minutes', 10)];

        return $address->channel === WebChatCheck::WHATSAPP
            ? __('Si tenemos ese número, te llegó por WhatsApp un código de seis números. Escríbelo aquí: vence en :minutes minutos.', $minutes)
            : __('Si tenemos ese correo, te llegó un código de seis números. Escríbelo aquí: vence en :minutes minutos.', $minutes);
    }

    private function say(Conversation $chat, string $text): void
    {
        $this->service->send($chat->refresh(), $text, 'agent:check:'.Str::ulid());
    }

    /** El mensaje con el código tapado, si trae uno. */
    public static function masked(string $text): string
    {
        return self::code($text)['masked'] ?? $text;
    }

    /**
     * El código dentro del mensaje: sus números, el mensaje con él tapado, si no decía nada más (`alone`) y si lo llama código (`named`).
     *
     * @return array{digits: string, masked: string, alone: bool, named: bool}|null
     */
    private static function code(string $text): ?array
    {
        $found = preg_match('/(?:c[oó]digo|clave|code)[^\d#$]{0,15}'.self::SIX.'/iu', $text, $m) === 1 || preg_match('/'.self::SIX.'/u', $text, $m) === 1;
        $digits = $found ? CheckCode::clean($m[1]) : null;
        if ($digits === null) {
            return null;
        }
        $rest = str_replace($m[1], '', $text);

        return ['digits' => $digits, 'masked' => str_replace($m[1], SecretText::MASK, $text), 'named' => preg_match(self::WORDS, $rest) === 1, 'alone' => self::nothingElse($rest)];
    }

    /** ¿Sin su correo o el código no queda nada que contestar? Si pide algo más («… quiero cancelarla»), eso le llega al agente. */
    private static function nothingElse(string $rest): bool
    {
        return preg_match('/[\p{L}\p{N}]/u', (string) preg_replace(self::ASIDE, ' ', $rest)) !== 1;
    }
}
