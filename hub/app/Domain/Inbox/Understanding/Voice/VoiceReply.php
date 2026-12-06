<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Log;

/**
 * Prepara la nota de voz de una respuesta del agente (0.24.0, docs/diseno/voz.md §3.3), sin enviarla:
 *
 * 1. `SpeechText` decide qué se dice y qué va por escrito; si es solo texto, no hay voz (sin aviso).
 * 2. El número debe mandar audio (`ChannelCapabilities::sends('audio')`).
 * 3. El cupo del día del espacio de trabajo (`VoiceSynthesis::reserve`).
 * 4. Genera el audio (OGG/Opus para WhatsApp, que lo muestra como nota de voz; `m4a` para Messenger e Instagram).
 * 5. Lo guarda como un archivo saliente de la bandeja (`InboxMedia::putOutbound`), que el proveedor baja de su URL firmada.
 *
 * Nunca lanza: si algo falla, `failed` con el motivo y la respuesta sale por escrito.
 */
final class VoiceReply
{
    public function __construct(private readonly VoiceSynthesizer $synthesizer, private readonly DriverRegistry $drivers) {}

    /** El formato que se pide para ese proveedor. */
    public static function formatFor(?string $provider): string
    {
        return in_array($provider, ['meta_cloud', 'imagina_whats'], true) ? 'ogg_opus' : 'm4a';
    }

    /** ¿Ese número puede mandar una nota de voz? */
    public function channelSendsAudio(?ChannelAccount $account): bool
    {
        return $account !== null && $this->drivers->capabilitiesOf($account)->sends('audio');
    }

    public function prepare(Workspace $workspace, ?ChannelAccount $account, string $reply, string $voice = '', float $speed = 1.0, string $alsoText = 'auto', bool $hasButtons = false): VoiceReplyResult
    {
        $plan = SpeechText::for($reply, $workspace, $alsoText, VoiceSynthesis::maxChars(), $hasButtons);
        if ($plan->textOnly) {
            return VoiceReplyResult::text($plan->reasons[0] ?? 'text', $plan);
        }
        if (! $this->channelSendsAudio($account)) {
            return VoiceReplyResult::text('no_audio', $plan);
        }
        if (! VoiceSynthesis::enabled()) {
            return VoiceReplyResult::failed('unavailable', $plan);
        }
        if (! VoiceSynthesis::reserve($workspace->id)) {
            return VoiceReplyResult::failed('limit', $plan);
        }

        try {
            $audio = $this->synthesizer->synthesize($plan->spoken, $voice, $speed, self::formatFor($account?->provider));
            $path = InboxMedia::putOutbound($workspace->id, $audio->bytes, $audio->mime);
        } catch (SynthesisFailed $e) {
            return VoiceReplyResult::failed($e->reason, $plan);
        } catch (\Throwable $e) {
            Log::warning('igr.voice.reply_failed', ['workspace' => $workspace->publicId(), 'error' => $e::class]);

            return VoiceReplyResult::failed('error', $plan);
        }

        return VoiceReplyResult::voice($plan, $path, $audio);
    }
}
