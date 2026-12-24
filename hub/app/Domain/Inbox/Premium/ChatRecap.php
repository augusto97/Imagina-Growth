<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Premium;

use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistantWords;
use App\Domain\Messaging\Support\SharedContent;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Resumen al abrir un chat largo o retomado (0.19.0, función `inbox_recap`, económica; inteligencia.md §6.16): dos
 * líneas, qué quiere el cliente y en qué quedó la conversación, para no leer 40 mensajes antes de responder.
 *
 * - Solo cuando vale la pena (`eligibility`): 30 mensajes o más, o un chat que se retoma después de 6 horas en calma
 *   con 10 mensajes o más (`igr-ai.inbox_recap`).
 * - Hechos = lo que se dijo, sin correos ni teléfonos (`PiiScrubber`): toda cifra del resumen está en la conversación
 *   (`NarrativeWriter`, CLAUDE.md §3.6). Sin IA no hay resumen (no hay una plantilla que sirva).
 * - En caché por el último mensaje: un mensaje nuevo lo invalida solo. Nada de la conversación va a los registros.
 */
final class ChatRecap
{
    public const FEATURE = 'inbox_recap';

    /** Mensajes que lee (los últimos). */
    private const HISTORY = 60;

    public function __construct(private readonly NarrativeWriter $writer) {}

    /**
     * Si el chat merece resumen y por qué.
     *
     * @return array{eligible: bool, reason: 'long'|'resumed'|null, messages: int, quiet_hours: int|null}
     */
    public static function eligibility(Conversation $conversation): array
    {
        /** @var array{min_messages?: int, resume_hours?: int, resume_min_messages?: int} $cfg */
        $cfg = (array) config('igr-ai.inbox_recap', []);
        $count = Message::query()->where('conversation_id', $conversation->id)->count();
        $lastTwo = Message::query()->where('conversation_id', $conversation->id)->orderByDesc('created_at')->orderByDesc('id')->limit(2)->pluck('created_at')->all();
        $quiet = null;
        if (count($lastTwo) === 2 && $lastTwo[0] instanceof CarbonInterface && $lastTwo[1] instanceof CarbonInterface) {
            $quiet = (int) floor($lastTwo[1]->diffInMinutes($lastTwo[0], true) / 60);
        }
        $reason = null;
        if ($count >= (int) ($cfg['min_messages'] ?? 30)) {
            $reason = 'long';
        } elseif ($count >= (int) ($cfg['resume_min_messages'] ?? 10) && $quiet !== null && $quiet >= (int) ($cfg['resume_hours'] ?? 6)) {
            $reason = 'resumed';
        }

        return ['eligible' => $reason !== null, 'reason' => $reason, 'messages' => $count, 'quiet_hours' => $quiet];
    }

    /**
     * @return array{eligible: bool, reason: 'long'|'resumed'|null, messages: int, quiet_hours: int|null, recap: array{wants: string, status: string}|null, generated_at: string|null}
     */
    public function for(Conversation $conversation): array
    {
        $info = self::eligibility($conversation);
        if (! $info['eligible']) {
            return $info + ['recap' => null, 'generated_at' => null];
        }
        $lastId = (string) Message::query()->where('conversation_id', $conversation->id)->orderByDesc('created_at')->orderByDesc('id')->value('id');
        $key = RedisKey::for($conversation->workspace_id, 'inbox:recap:'.$conversation->id.':'.$lastId);
        /** @var array{recap: array{wants: string, status: string}|null, generated_at: string|null}|null $cached */
        $cached = Cache::get($key);
        if ($cached === null) {
            $cached = $this->generate($conversation);
            // Sin resumen (IA apagada, sin cupo o cifras inventadas): se vuelve a intentar en 10 minutos, no en cada apertura.
            Cache::put($key, $cached, $cached['recap'] !== null ? now()->addDays(7) : now()->addMinutes(10));
        }

        return $info + $cached;
    }

    /** @return array{recap: array{wants: string, status: string}|null, generated_at: string|null} */
    private function generate(Conversation $conversation): array
    {
        $lines = self::transcript($conversation);
        if ($lines === []) {
            return ['recap' => null, 'generated_at' => null];
        }
        $transcript = mb_substr(implode("\n", $lines), -12000);
        $result = $this->writer->write(
            AiRequest::ask($conversation->workspace_id, self::FEATURE, self::system(), "Conversación (la última línea es lo más reciente):\n".$transcript, self::schema()),
            [$transcript],
            fn () => '',
        );
        $wants = trim((string) ($result->json['quiere'] ?? ''));
        $status = trim((string) ($result->json['estado'] ?? ''));
        if (! $result->fromAi() || $wants === '' || $status === '') {
            return ['recap' => null, 'generated_at' => null];
        }

        return ['recap' => ['wants' => mb_substr($wants, 0, 240), 'status' => mb_substr($status, 0, 240)], 'generated_at' => now()->toIso8601String()];
    }

    /**
     * @param  CarbonInterface|null  $since  solo desde entonces (0.88.0: lo de esta vez, para decir cómo termina)
     * @return list<string> las líneas de la conversación, sin correos ni teléfonos
     */
    public static function transcript(Conversation $conversation, ?CarbonInterface $since = null): array
    {
        $rows = Undelivered::said(Message::query()->where('conversation_id', $conversation->id))->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY)->get()->reverse();
        $lines = [];
        foreach ($rows as $m) {
            $text = trim(SharedContent::forAi((array) $m->payload));
            if ($text === '') {
                continue;
            }
            // Lo que contestó otro asistente conectado al número (0.87.0) no lo dijo el negocio.
            $who = OtherAssistantWords::wrote($m) ? OtherAssistantWords::SPEAKER : ($m->direction === 'in' ? 'Cliente' : 'Negocio');
            $lines[] = $who.': '.PiiScrubber::scrub(mb_substr($text, 0, 600));
        }
        if ($rows->contains(OtherAssistantWords::wrote(...))) {
            $lines[] = OtherAssistantWords::NOTE;
        }

        return $lines;
    }

    public static function system(): string
    {
        return 'Resumes una conversación de WhatsApp entre un negocio de Latinoamérica y su cliente para la persona del equipo que la va a retomar. '
            .'Devuelve dos frases cortas en español neutro (máximo 25 palabras cada una): «quiere», qué busca o pide el cliente, y «estado», en qué quedó la conversación y qué falta hacer. '
            .'Usa solo lo que está en la conversación, con las cifras tal como aparecen; no inventes precios, fechas ni acuerdos. Sin nombres propios, correos ni teléfonos, sin saludos ni listas.';
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return ['type' => 'object', 'properties' => ['quiere' => ['type' => 'string'], 'estado' => ['type' => 'string']],
            'required' => ['quiere', 'estado'], 'additionalProperties' => false];
    }
}
