<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Data\AiTool;

/**
 * `transfer_to_agent(agent, reason, summary)` (0.23.0, docs/diseno/varios-agentes.md §3.4): pasar el chat a otro agente
 * del equipo. Solo si el agente del turno puede pasar (`transfer.enabled`) y hay a quién (`AgentRun::transferTargets`,
 * los activos publicados a los que puede pasar). La herramienta solo deja el pedido en el turno: lo aplica
 * `TransferConversationAgent` después de la respuesta del modelo, con sus topes. «Cuándo» del agente va en la
 * descripción.
 */
final class TransferTools
{
    public const NAME = 'transfer_to_agent';

    public const REASON_MAX = 200;

    public const SUMMARY_MAX = 600;

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        $targets = $run->transferTargets;
        if ($targets === []) {
            return [];
        }
        $keys = array_values(array_map(fn (array $t) => $t['key'], $targets));
        $when = $run->agent?->transferRules()['when'];
        $description = 'Pasa este chat a otro agente del equipo cuando lo que necesita la persona es de lo que atiende ese agente (ver «Otros agentes del equipo»). '
            .'Deja un resumen para que siga sin volver a preguntar. No escribas una respuesta para el cliente: el otro agente le responde.'
            .($when !== null && $when !== '' ? ' Cuándo pasarlo: '.$when : '');

        return [new AiTool(self::NAME, mb_substr($description, 0, 1000),
            ['type' => 'object', 'properties' => (object) [
                'agent' => ['type' => 'string', 'enum' => $keys, 'description' => 'La clave del agente que sigue'],
                'reason' => ['type' => 'string', 'description' => 'En una frase: por qué lo pasas.'],
                'summary' => ['type' => 'string', 'description' => 'Para el otro agente, en 1 a 3 frases: qué quiere la persona y lo que ya se sabe. Sin datos que la persona no haya escrito.'],
            ], 'required' => ['agent', 'reason', 'summary'], 'additionalProperties' => false],
            function (array $in) use ($run, $keys): array {
                $agent = (string) ($in['agent'] ?? '');
                $current = $run->agent->key ?? AgentProfile::MAIN;
                if ($agent === $current || ! in_array($agent, $keys, true)) {
                    return ['ok' => false, 'note' => 'No puedes pasar el chat a ese agente. Responde tú con lo que sabes o pásalo a una persona.'];
                }
                $run->transferRequest = [
                    'agent' => $agent,
                    'reason' => mb_substr(trim((string) ($in['reason'] ?? '')), 0, self::REASON_MAX),
                    'summary' => mb_substr(trim((string) ($in['summary'] ?? '')), 0, self::SUMMARY_MAX),
                ];

                return ['ok' => true, 'next' => 'Listo: el otro agente le responde. No escribas nada más.'];
            })];
    }
}
