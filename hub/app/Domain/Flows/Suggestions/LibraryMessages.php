<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Los mensajes de la biblioteca que una mejora puede poner (0.89.0): cuál es el WhatsApp de cada correo, qué datos necesita cada uno y si ya se
 * puede enviar o primero lo tiene que aprobar Meta.
 */
final class LibraryMessages
{
    public const READY = 'ready';

    /** Hay que mandarlo a la revisión de Meta, o ya está en ella. */
    public const NEEDS_META = 'needs_meta';

    /** Meta lo rechazó o lo pausó, o el número no puede mandar plantillas nuevas. */
    public const BLOCKED = 'blocked';

    /** @var array<string, string>|null */
    private static ?array $pairs = null;

    /**
     * El WhatsApp que dice lo mismo que ese correo: el que lo acompaña en un recorrido de la biblioteca (uno sale si el otro no se puede) o el
     * del mismo nombre. Solo mensajes de marketing: un aviso de pedido o de cita tiene sus propias respuestas y pasos.
     */
    public static function whatsappOf(string $emailKey): ?string
    {
        if (self::$pairs === null) {
            self::$pairs = [];
            foreach (FlowLibrary::all() as $definition) {
                $graph = Graph::fromArray((array) ($definition['graph'] ?? []));
                foreach ($graph->nodesOfType(NodeTypes::SEND_WHATSAPP) as $whatsapp) {
                    $email = $graph->node((string) $graph->next($whatsapp['id'], 'failed')) ?? self::sibling($graph, $whatsapp['id']);
                    if ($email !== null && $email['type'] === NodeTypes::SEND_EMAIL && LibraryAdapter::isMarketingWhatsapp($whatsapp)) {
                        self::$pairs[(string) ($email['config']['template_key'] ?? '')] ??= (string) ($whatsapp['config']['template_key'] ?? '');
                    }
                }
            }
        }
        $same = 'wa_'.$emailKey;

        return self::$pairs[$emailKey] ?? ((TemplateLibrary::entry($same)['category'] ?? null) === 'marketing' ? $same : null);
    }

    /** @return list<string> los datos que ese mensaje muestra tal cual (`TemplateNeeds`) */
    public static function needs(string $key): array
    {
        $attributes = TemplateLibrary::attributes($key);
        $texts = [(string) ($attributes['subject'] ?? ''), (string) ($attributes['preheader'] ?? ''), (string) ($attributes['body_html'] ?? ''), (string) ($attributes['body_text'] ?? '')];
        $variables = (array) ($attributes['variables'] ?? []);
        array_walk_recursive($variables, function (mixed $value) use (&$texts): void {
            $texts[] = is_string($value) ? $value : '';
        });

        return TemplateNeeds::ofParts($texts)['needs'];
    }

    /** ¿Ese mensaje ya se puede enviar en este negocio? Un correo, siempre: se instala al aplicar. */
    public static function state(Workspace $workspace, string $key, ?string $accountId = null): string
    {
        if ((TemplateLibrary::entry($key)['channel'] ?? null) !== 'whatsapp') {
            return self::READY;
        }
        if (WhatsAppApproval::textOnly($workspace->id)) {
            return self::READY; // un número que no usa plantillas de Meta: al instalarla ya se puede enviar
        }
        $installed = TemplateRef::resolve($workspace->id, 'whatsapp', null, $key) !== null;
        $problem = TemplateRef::whatsappProblem($workspace->id, null, $key, $accountId);

        return match (true) {
            $installed && $problem === null => self::READY,
            $problem === null || in_array($problem['code'], [WhatsAppApproval::PENDING, WhatsAppApproval::NOT_LINKED], true) => self::canSubmit($accountId) ? self::NEEDS_META : self::BLOCKED,
            default => self::BLOCKED,
        };
    }

    /** ¿Hay un número oficial (el elegido o el principal) con el que mandar un mensaje nuevo a la revisión de Meta? */
    private static function canSubmit(?string $accountId): bool
    {
        $account = ChannelAccount::query()->where('channel', 'whatsapp')->where('provider', 'meta_cloud')->whereIn('status', ChannelAccount::CONNECTED)
            ->when($accountId !== null, fn ($q) => $q->whereKey(TemplateRef::decode((string) $accountId)))->orderByDesc('is_default')->orderBy('created_at')->first();

        return $account !== null && $account->credential('waba_id') !== null && $account->credential('access_token') !== null;
    }

    /**
     * El correo de la otra rama de la misma división por canal.
     *
     * @return array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}|null
     */
    private static function sibling(Graph $graph, string $whatsapp): ?array
    {
        foreach ($graph->nodesOfType(NodeTypes::CHANNEL_SPLIT) as $split) {
            if ($graph->next($split['id'], 'whatsapp') === $whatsapp) {
                return $graph->node((string) $graph->next($split['id'], 'email'));
            }
        }

        return null;
    }
}
