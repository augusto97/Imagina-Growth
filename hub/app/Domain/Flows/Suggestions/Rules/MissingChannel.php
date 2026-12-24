<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions\Rules;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Suggestions\FlowCase;
use App\Domain\Flows\Suggestions\GraphEdit;
use App\Domain\Flows\Suggestions\LibraryMessages;
use App\Domain\Flows\Suggestions\MessagePath;
use App\Domain\Flows\Suggestions\Proposal;
use App\Domain\Flows\Support\TriggerData;

/**
 * Falta el canal que leen: solo manda correos y por lo menos 4 de cada 10 personas que entran aceptaron WhatsApp. El primer mensaje pasa a salir
 * por WhatsApp y el correo de siempre queda para quien no lo acepta: nadie recibe más mensajes que hoy.
 */
final class MissingChannel implements SuggestionRule
{
    private const MIN_SHARE = 0.4;

    /** El de un correo propio del negocio, por cómo empieza la automatización. */
    private const BY_EVENT = [
        'cart.abandoned' => 'wa_abandoned_cart_1', 'checkout.started' => 'wa_abandoned_checkout', 'order.payment_pending' => 'wa_payment_pending_1', 'quote.sent' => 'wa_quote_followup_1',
    ];

    public function key(): string
    {
        return 'missing_channel';
    }

    public function propose(FlowCase $case): ?Proposal
    {
        if (! $case->whatsapp || $case->path === null) {
            return null;
        }
        foreach ($case->graph->nodesOfType(...MessagePath::MESSAGES) as $node) {
            if ($node['type'] !== NodeTypes::SEND_EMAIL) {
                return null;
            }
        }
        $entered = $case->entered();
        $accept = $entered >= FlowCase::MIN_PEOPLE ? $case->figures->acceptWhatsapp($case->flow->id) : [];
        $people = array_sum($accept);
        if ($entered < FlowCase::MIN_PEOPLE || $people / $entered < self::MIN_SHARE) {
            return null;
        }
        foreach ($case->path->turns() as $turn => $emails) {
            $texts = $this->texts($case, $emails, $turn === 0);
            if ($texts === null) {
                continue;
            }
            $edit = new GraphEdit($case->graph);
            foreach ($emails as $email) {
                self::add($edit, $case, $email, $texts[$email['id']]);
            }

            return new Proposal($this->key(), $case, $edit, ['entered' => $entered, 'people' => $people, 'first' => $turn === 0], $people, 1.0, whatsapp: $accept);
        }

        return null;
    }

    /**
     * El WhatsApp de cada correo de ese turno, o null si alguno no tiene uno que diga lo mismo con los datos que hay.
     *
     * @param  list<array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}>  $emails
     * @return array<string, string>|null
     */
    private function texts(FlowCase $case, array $emails, bool $first): ?array
    {
        $out = [];
        foreach ($emails as $email) {
            $template = $case->template($email);
            $library = $template?->library_key;
            $key = $library !== null ? LibraryMessages::whatsappOf($library) : ($first && ! $case->showsCoupon($email) ? self::BY_EVENT[$case->event()] ?? null : null);
            if ($template === null || $key === null || ! FlowCase::isMarketing($email) || LibraryMessages::state($case->workspace, $key) === LibraryMessages::BLOCKED
                || TriggerData::missing(LibraryMessages::needs($key), (array) $case->flow->trigger, $case->graph, $email['id']) !== []) {
                return null;
            }
            $out[$email['id']] = $key;
        }

        return $out;
    }

    /** @param  array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}  $email */
    private static function add(GraphEdit $edit, FlowCase $case, array $email, string $key): void
    {
        $config = ['template_key' => $key, 'kind' => 'marketing'];
        $split = null;
        foreach ($case->graph->nodesOfType(NodeTypes::CHANNEL_SPLIT) as $node) {
            $split = $case->graph->next($node['id'], 'email') === $email['id'] ? $node : $split;
        }
        if ($split !== null) {
            // Quien no tiene correo también entra: la división mira primero WhatsApp.
            $whatsapp = $edit->beside($email['id'], NodeTypes::SEND_WHATSAPP, $config, 'wa');
            $edit->configure($split['id'], ['channels' => ['whatsapp', ...array_values(array_diff((array) ($split['config']['channels'] ?? []), ['whatsapp']))]]);
            $edit->connect($split['id'], $whatsapp, 'whatsapp');
            $edit->connect($whatsapp, $email['id'], 'failed');

            return;
        }
        $whatsapp = $edit->before($email['id'], NodeTypes::SEND_WHATSAPP, $config, 'wa', 'failed');
        $next = $case->graph->next($email['id']);
        if ($next !== null) {
            $edit->connect($whatsapp, $next);
        }
    }
}
