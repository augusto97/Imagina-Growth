<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\HelpPage\Support\HelpHeir;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;

/**
 * Lo nuevo reemplaza lo de antes (0.14.0): al enseñarle algo que choca o repite, el dueño puede quitar lo que ya sabía.
 * Las preguntas frecuentes y los textos se borran; las reglas dejan de usarse. La ficha y las instrucciones no se tocan
 * aquí (se cambian en su lugar). Devuelve las referencias que retiró.
 *
 * Si la que se borra estaba en la página de ayuda, lo que se acaba de guardar queda en su dirección (0.91.0, `HelpHeir`).
 */
final class RetireKnowledge
{
    public function __construct(private readonly SaveKnowledgeSource $sources, private readonly SaveAgentLesson $lessons, private readonly RecordAuditLog $audit) {}

    /**
     * @param  list<string>  $refs
     * @param  list<string>  $keep  lo que se acaba de guardar (nunca se retira)
     * @return list<string>
     */
    public function handle(Workspace $workspace, array $refs, string $userId, array $keep = []): array
    {
        $done = $places = [];
        foreach (array_values(array_unique($refs)) as $ref) {
            if (in_array($ref, $keep, true)) {
                continue;
            }
            if (str_starts_with($ref, KnowledgeSource::ID_PREFIX.'_')) {
                $id = PrefixedId::decode(KnowledgeSource::ID_PREFIX, $ref);
                $source = $id !== null ? KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereKey($id)->whereIn('kind', ['faq', 'text'])->first() : null;
                if ($source !== null) {
                    $places[] = HelpHeir::leaving($source);
                    $this->sources->delete($source);
                    $done[] = $ref;
                }
            } elseif (str_starts_with($ref, AgentLesson::ID_PREFIX.'_')) {
                $id = PrefixedId::decode(AgentLesson::ID_PREFIX, $ref);
                $lesson = $id !== null ? AgentLesson::query()->where('workspace_id', $workspace->id)->whereKey($id)->where('status', '!=', 'dismissed')->first() : null;
                if ($lesson !== null) {
                    $this->lessons->update($lesson, null, 'dismissed', $userId);
                    $done[] = $ref;
                }
            }
        }
        $new = $places !== [] && $keep !== [] ? PrefixedId::decode(KnowledgeSource::ID_PREFIX, $keep[0]) : null;
        if ($new !== null) {
            HelpHeir::take($places, KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereKey($new)->first());
        }
        if ($done !== []) {
            $this->audit->handle('agent.knowledge_replaced', null, ['refs' => $done], $workspace->id, null, $userId);
        }

        return $done;
    }
}
