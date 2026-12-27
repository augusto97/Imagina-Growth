<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Str;

/**
 * Cómo atiende la IA los correos (0.96.0, `ai_agent_settings.mail`, docs/diseno/correo-que-entra.md §4.3). Va aparte de los chats porque un correo se
 * escribe distinto y casi nadie quiere que salga solo desde el primer día: nace apagado.
 *
 * - `mode`: `off` no hace nada, `assist` deja el borrador para que alguien lo mande y `auto` contesta. Vale para todas las direcciones del negocio,
 *   también las que agregue después; `addresses` guarda solo las que tienen otro.
 * - **Cómo escribe:** `tone` (notas; sin ellas, el del agente), `length`, `emojis` (ninguno de fábrica), `greeting`, `closing` y `examples`, que
 *   enseñan el estilo. La firma no se elige aquí: la pone el envío (`MailSignatures`).
 *
 * Lo demás es el agente de siempre: lo que sabe, lo que puede hacer, a quién atiende y cuándo pasa el chat. Y tiene que estar encendido.
 *
 * @phpstan-type Example array{id: string, mail: string, reply: string}
 * @phpstan-type Rules array{mode: string, addresses: array<string, string>, tone: string|null, length: string, emojis: string, greeting: string|null, closing: string|null, examples: list<Example>}
 */
final class AgentMail
{
    public const MODES = ['off', 'assist', 'auto'];

    /** El largo y desde cuántas letras ya es demasiado. */
    public const LENGTHS = ['short' => 900, 'normal' => 1600, 'detailed' => 3000];

    public const EMOJIS = AgentSettings::EMOJIS;

    public const TONE_MAX = 400;

    public const LINE_MAX = 120;

    public const EXAMPLES_MAX = 6;

    public const EXAMPLE_MAIL_MAX = 800;

    public const EXAMPLE_REPLY_MAX = 1500;

    /** Lo que cambia cómo suena, sin quién contesta: es lo que se puede probar o llevar a otro negocio. */
    public const VOICE = ['tone', 'length', 'emojis', 'greeting', 'closing', 'examples'];

    /** @return Rules */
    public static function normalize(mixed $saved): array
    {
        $m = is_array($saved) ? $saved : [];
        $pick = fn (string $key, array $allowed, string $default): string => in_array($m[$key] ?? null, $allowed, true) ? (string) $m[$key] : $default;
        $mode = $pick('mode', self::MODES, 'off');
        $addresses = [];
        foreach (is_array($m['addresses'] ?? null) ? $m['addresses'] : [] as $id => $own) {
            if (preg_match('/^'.ChannelAccount::ID_PREFIX.'_[0-9A-Z]{26}$/', (string) $id) === 1 && in_array($own, self::MODES, true) && $own !== $mode) {
                $addresses[(string) $id] = (string) $own;
            }
        }
        ksort($addresses);

        return [
            'mode' => $mode,
            'addresses' => $addresses,
            'tone' => self::text($m['tone'] ?? null, self::TONE_MAX),
            'length' => $pick('length', array_keys(self::LENGTHS), 'short'),
            'emojis' => $pick('emojis', self::EMOJIS, 'none'),
            'greeting' => self::text($m['greeting'] ?? null, self::LINE_MAX),
            'closing' => self::text($m['closing'] ?? null, self::LINE_MAX),
            'examples' => self::examples($m['examples'] ?? null),
        ];
    }

    /** Qué hace con lo que llega a esa dirección: lo suyo o lo de todas. Con el agente apagado, nada. */
    public static function modeOf(AgentSettings $settings, ?string $mailboxId): string
    {
        $rules = $settings->mailRules();

        return ! $settings->enabled ? 'off' : ($rules['addresses'][ChannelAccount::ID_PREFIX.'_'.$mailboxId] ?? $rules['mode']);
    }

    public static function modeFor(AgentSettings $settings, Conversation $chat): string
    {
        return self::modeOf($settings, $chat->channel_account_id);
    }

    /**
     * Sin correos ni teléfonos en lo que escribió el cliente: puede ser el correo de una persona de verdad. Lo que respondió el negocio queda como
     * está.
     *
     * @return list<Example>
     */
    private static function examples(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $item) {
            $mail = is_array($item) && is_string($item['mail'] ?? null) ? trim((string) PiiScrubber::scrub($item['mail'])) : '';
            $reply = is_array($item) && is_string($item['reply'] ?? null) ? trim($item['reply']) : '';
            if ($mail === '' || $reply === '') {
                continue;
            }
            $id = is_string($item['id'] ?? null) && preg_match('/^[a-z0-9]{4,16}$/', $item['id']) === 1 && ! isset($out[$item['id']]) ? $item['id'] : Str::lower(Str::random(8));
            $out[$id] = ['id' => $id, 'mail' => trim(mb_substr($mail, 0, self::EXAMPLE_MAIL_MAX)), 'reply' => trim(mb_substr($reply, 0, self::EXAMPLE_REPLY_MAX))];
        }

        return array_slice(array_values($out), 0, self::EXAMPLES_MAX);
    }

    private static function text(mixed $value, int $max): ?string
    {
        $text = is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value) ?? '') : '';

        return $text !== '' ? trim(mb_substr($text, 0, $max)) : null;
    }
}
