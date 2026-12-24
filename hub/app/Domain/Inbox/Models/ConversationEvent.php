<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Support\ChatActor;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Historia de una conversación (y la base de las métricas por agente):
 * `opened`, `assigned`, `unassigned`, `status`, `label`, `ai_mode`, `handoff`, `team_notified` (la IA
 * le avisó al equipo sin soltar el chat, 0.14.0; `data.what`),
 * `message` (un envío de la bandeja con su autor), `first_response` (`{seconds, own_seconds?}`, `ResponseClock`; con el actor `ai`,
 * la primera de la IA), `note`,
 * `sale` y `optin_asked`/`optin_answered` («Pedir permiso», 0.32.0: `TeamOptIn`). `actor` es el ID del usuario, `ai` o `system`. Sin datos personales.
 * `team_question`, `team_answered` y `team_question_expired` (0.87.0): lo que la IA le preguntó al equipo; `data.question` es solo el
 * id (`atq_…`) y el texto se lee, descifrado, al abrir el chat (`TeamQuestionCards::texts`). También lo que pidió permiso para hacer
 * (0.90.0), con `team_question_withdrawn` si el cliente ya no lo quiso antes de que alguien decidiera. `order_check` (0.87.0): la IA quedó de
 * avisarle de un pedido (`{number, waiting_for}`, `Agent\Orders\OrderChecks`).
 * `identity_check` (0.90.0, `WebChat\Verify`): comprobar quién es en el chat de la web. `data.state`: `asked` (se lo pidió la IA o alguien del equipo),
 * `verified` (`{channel, to, from?}`; `from`: el chat que dejó), `moved` (`{chat}`, pasó al chat de quien comprobó ser), `shared` (`{channel, to}`, ese dato es de
 * varias personas), `unsent` (`{channel, to, reason}`, no salió el código), `declined`, `left` (`{channel}`, cerró su sesión) o `account` (`{contact}`, entró en la
 * tienda con esa cuenta, que no basta). `to` va tapado («a•••@correo.co»): nunca el correo, el número ni el código.
 * `other_assistant` (0.87.0, `OtherAssistant`): otra herramienta conectada al número tomó el chat, volvió a llegar aquí o nos lo pasaron; con ese
 * mismo actor, un `message` es lo que ella contestó.
 * Lo que hace una automatización (0.93.0) tiene el actor `flow` y cuál fue en `data.flow` (`fl_…`, `ChatActor`). `rule_move` no es una línea:
 * cuenta las veces que las reglas pasaron el chat en el día (`RuleMoves`).
 * `file_erased` (0.88.0, `EraseClientFile`): alguien borró un archivo del cliente (`{message, what, reason}`); el chat lo dice en ese mensaje.
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string $kind
 * @property string $actor
 * @property array<string, mixed>|null $data
 * @property CarbonInterface $created_at
 */
class ConversationEvent extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['workspace_id', 'conversation_id', 'kind', 'actor', 'data', 'created_at'];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'datetime'];
    }

    /** @param array<string, mixed> $data */
    public static function record(string $workspaceId, string $conversationId, string $kind, string $actor, array $data = []): self
    {
        $flow = ChatActor::flowId($actor);
        if ($flow !== null) {
            [$actor, $data] = [ChatActor::FLOW, $data + ['flow' => PrefixedId::encode(Flow::ID_PREFIX, $flow)]];
        }

        return self::query()->create([
            'workspace_id' => $workspaceId, 'conversation_id' => $conversationId, 'kind' => $kind,
            'actor' => mb_substr($actor, 0, 32), 'data' => $data === [] ? null : $data, 'created_at' => now(),
        ]);
    }
}
