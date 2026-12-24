<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\ChatOrganizing;
use App\Domain\Onboarding\Kits\KitItem;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;

/**
 * Las etiquetas de los chats (0.89.0): entran en la lista del agente («Ordena el chat», `ChatOrganizing`), en su borrador, con cuándo
 * poner cada una. Si el equipo ya usa una con ese nombre, se respeta como la escribe. Si la lista estaba vacía queda prendido que las
 * ponga; si el negocio la tenía apagada, sigue apagada.
 */
final class LabelsPart extends KitPart
{
    private const SWITCH = '_enabled';

    public function __construct(private readonly InboxQuery $inbox) {}

    public function key(): string
    {
        return 'labels';
    }

    public function module(): string
    {
        return 'ai_agent';
    }

    public function items(KitRun $run): array
    {
        $list = array_column($run->agent()->organizeRules()['labels']['list'], 'name');
        $mine = array_map(KitText::name(...), $list);
        // Se muestra y se agrega con la escritura del negocio: la de su lista o la que su equipo ya pone en los chats.
        $own = array_combine($mine, $list);
        $used = [];
        foreach ($this->inbox->labels((string) $run->userId, true) as $label) {
            $used[KitText::name($label)] ??= $label;
        }
        $left = ChatOrganizing::LABELS_MAX - count($list);
        $out = [];
        foreach ($run->kit->labels as $label) {
            $name = KitText::name($label['name']);
            $entry = $run->ledger->find($this->key(), $name);
            $state = match (true) {
                in_array($name, $mine, true) => KitItem::HAVE,
                $entry !== null => KitItem::GONE,
                $left <= 0 => KitItem::FULL,
                default => KitItem::NEW,
            };
            $left -= $state === KitItem::NEW ? 1 : 0;
            $out[] = new KitItem($name, $own[$name] ?? $used[$name] ?? $label['name'], $state, self::detail([__('kits.detail.when_label') => $label['when']]), [], match (true) {
                $state === KitItem::FULL => (string) __('kits.full.labels', ['max' => ChatOrganizing::LABELS_MAX]),
                $state === KitItem::NEW && isset($used[$name]) => (string) __('kits.notices.label_used'),
                default => null,
            });
        }

        return $out;
    }

    public function apply(KitRun $run): array
    {
        $items = $this->items($run);
        $new = array_values(array_filter($items, fn (KitItem $i): bool => $i->state === KitItem::NEW));
        if ($new === []) {
            return $items;
        }
        $when = [];
        foreach ($run->kit->labels as $label) {
            $when[KitText::name($label['name'])] = $label['when'];
        }
        $run->editAgent(function (AgentSettings $agent) use ($run, $new, $when): void {
            $rules = $agent->organizeRules();
            if ($rules['labels']['list'] === [] && ! $rules['labels']['enabled']) {
                $rules['labels']['enabled'] = true;
                $run->ledger->put($this->key(), self::SWITCH, 'setting', null, '');
            }
            foreach ($new as $item) {
                $label = ['name' => $item->title, 'when' => $when[$item->key]];
                $rules['labels']['list'][] = $label;
                $run->ledger->put($this->key(), $item->key, $this->key(), $item->title, KitText::hash($label));
            }
            $agent->organize = $rules;
        });

        return $items;
    }

    public function undo(KitRun $run, array $entries): array
    {
        $kept = [];
        $run->editAgent(function (AgentSettings $agent) use ($entries, &$kept): void {
            $rules = $agent->organizeRules();
            $added = array_column(array_filter($entries, fn (array $e): bool => $e['item'] !== self::SWITCH), 'hash', 'id');
            $list = [];
            foreach ($rules['labels']['list'] as $label) {
                $hash = $added[$label['name']] ?? null;
                if ($hash === null || $hash !== KitText::hash($label)) {
                    $list[] = $label;
                }
                if ($hash !== null && $hash !== KitText::hash($label)) {
                    $kept[] = $label['name'];
                }
            }
            $rules['labels']['list'] = $list;
            if ($list === [] && in_array(self::SWITCH, array_column($entries, 'item'), true)) {
                $rules['labels']['enabled'] = false;
            }
            $agent->organize = $rules;
        });

        return $kept;
    }
}
