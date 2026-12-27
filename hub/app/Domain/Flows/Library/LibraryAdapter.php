<?php

declare(strict_types=1);

namespace App\Domain\Flows\Library;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ajusta un flujo de la biblioteca al espacio de trabajo antes de crearlo:
 *
 * - Sin una cuenta de WhatsApp activa, quita los pasos de WhatsApp: quien
 *   llegaba a uno sigue por su rama «falló» (el correo de respaldo) o, si no
 *   tiene, por su salida normal; y las divisiones por canal dejan de ofrecerlo.
 *   Así una tienda que solo tiene correo activa el flujo en un clic.
 * - Al revés (0.23.2): con WhatsApp y sin correo, quita los pasos de correo de
 *   los flujos que también escriben por WhatsApp. Una tienda que atiende solo
 *   por WhatsApp prende los carritos abandonados sin conectar un correo. Un
 *   flujo que solo manda correos queda igual y sigue pidiendo el correo.
 * - Con un WhatsApp que no manda marketing (no oficial: Imagina Whats, Zender;
 *   0.28.0, cumplimiento.md §5.2), quita los pasos de WhatsApp de marketing
 *   (`isMarketingWhatsapp`) y las divisiones por canal dejan de ofrecerlo: esos
 *   recordatorios salen por correo si lo hay; los de utilidad (avisos de pedido,
 *   pago pendiente, contraentrega) siguen saliendo por ese WhatsApp.
 * - Las plantillas que faltan y existen en la biblioteca de M08 se instalan
 *   (`TemplateLibrary::install` es idempotente).
 * - Con los avisos del navegador encendidos (0.57.0, `hasPush`), el carrito y el
 *   pago abandonados (`PUSH_FLOWS`) suman al principio un `send_push` que lleva
 *   al carrito. Los flujos ya instalados no cambian.
 */
final class LibraryAdapter
{
    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    public static function forWorkspace(array $definition, string $workspaceId, ?bool $hasWhatsapp = null, ?bool $hasEmail = null, ?bool $whatsappMarketing = null, ?bool $hasPush = null): array
    {
        if (! is_array($definition['graph'] ?? null)) {
            return $definition;
        }
        if (isset(self::PUSH_FLOWS[$definition['key'] ?? '']) && ($hasPush ?? self::hasPush($workspaceId))) {
            $definition = self::withPush($definition);
        }
        if (! ($hasWhatsapp ?? self::hasWhatsapp($workspaceId))) {
            $definition['graph'] = self::withoutWhatsapp($definition['graph']);

            return $definition;
        }
        if (self::hasMarketingWhatsapp($definition['graph']) && ! ($whatsappMarketing ?? self::whatsappSendsMarketing($workspaceId))) {
            $definition['graph'] = self::withoutWhatsappMarketing($definition['graph']);
        }
        if (self::writesByWhatsapp($definition['graph']) && ! ($hasEmail ?? self::hasEmail($workspaceId))) {
            $definition['graph'] = self::withoutEmail($definition['graph']);
        }

        return $definition;
    }

    /**
     * Los flujos que suman un aviso del navegador al principio (0.57.0): el paso después del que va y su rama.
     *
     * @var array<string, array{after: string, branch: string|null}>
     */
    public const PUSH_FLOWS = [
        'abandoned_cart' => ['after' => 'w1', 'branch' => null],
        'abandoned_checkout' => ['after' => 'we', 'branch' => 'timeout'],
    ];

    /** ¿El espacio de trabajo tiene los avisos del navegador encendidos y una tienda donde se puedan usar? */
    public static function hasPush(string $workspaceId): bool
    {
        $workspace = Workspace::query()->find($workspaceId);

        return $workspace !== null && ShopperPush::settings($workspace)['enabled'] && ShopperPush::unavailableReason($workspace) === null;
    }

    /**
     * El flujo con el aviso del navegador (`push1`) en su lugar de `PUSH_FLOWS`: «¿Olvidaste algo?» con el enlace al
     * carrito. Sin suscripción el paso sigue sin frenar el flujo (`SendPushHandler`).
     *
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    public static function withPush(array $definition): array
    {
        $spot = self::PUSH_FLOWS[$definition['key'] ?? ''] ?? null;
        $graph = is_array($definition['graph'] ?? null) ? $definition['graph'] : null;
        if ($spot === null || $graph === null) {
            return $definition;
        }
        /** @var list<array<string, mixed>> $nodes */
        $nodes = array_values((array) ($graph['nodes'] ?? []));
        /** @var list<array{from: string, to: string, branch?: string}> $edges */
        $edges = array_values((array) ($graph['edges'] ?? []));
        foreach ($nodes as $node) {
            if (($node['type'] ?? null) === NodeTypes::SEND_PUSH) {
                return $definition;
            }
        }
        $found = false;
        $rewired = [];
        foreach ($edges as $edge) {
            if (! $found && $edge['from'] === $spot['after'] && ($edge['branch'] ?? null) === $spot['branch']) {
                $rewired[] = ['from' => 'push1', 'to' => $edge['to']];
                $edge = ['from' => $edge['from'], 'to' => 'push1'] + (isset($edge['branch']) ? ['branch' => $edge['branch']] : []);
                $found = true;
            }
            $rewired[] = $edge;
        }
        if (! $found) {
            return $definition;
        }
        $edges = $rewired;
        $nodes[] = ['id' => 'push1', 'type' => NodeTypes::SEND_PUSH, 'config' => [
            'title' => __('¿Olvidaste algo?'),
            'body' => __('Tu carrito te espera en {{ tienda.nombre }}.'),
            'link' => 'cart',
        ]];
        $definition['graph'] = ['nodes' => LibraryGraph::layout($nodes, $edges), 'edges' => $edges];

        return $definition;
    }

    /** ¿Alguna cuenta de WhatsApp activa manda marketing? Un WhatsApp no oficial no (ChannelCapabilities). */
    public static function whatsappSendsMarketing(string $workspaceId): bool
    {
        $registry = app(DriverRegistry::class);
        foreach (DB::table('channel_accounts')->where('workspace_id', $workspaceId)->where('channel', 'whatsapp')->whereIn('status', ChannelAccount::CONNECTED)->pluck('provider') as $provider) {
            try {
                if ($registry->for((string) $provider)->capabilities()->marketing) {
                    return true;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }

    /**
     * ¿Es un paso de WhatsApp de marketing? El tipo de mensaje del paso (`kind`, marketing si no dice) decide: la
     * confirmación de un pedido contraentrega es de utilidad y sale por cualquier WhatsApp.
     *
     * @param  array<string, mixed>  $node
     */
    public static function isMarketingWhatsapp(array $node): bool
    {
        if (($node['type'] ?? null) !== 'send_whatsapp') {
            return false;
        }

        return (MessageKind::tryFrom((string) ($node['config']['kind'] ?? 'marketing')) ?? MessageKind::Marketing)->isCommercial();
    }

    /** @param  array<string, mixed>  $graph */
    public static function hasMarketingWhatsapp(array $graph): bool
    {
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            if (is_array($node) && self::isMarketingWhatsapp($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sin los pasos de WhatsApp de marketing (el número no oficial no los manda): quien llegaba a uno sigue por su rama
     * «falló» o por su salida normal y las divisiones por canal dejan de ofrecer WhatsApp. El seguimiento y la
     * reactivación con IA no cambian: eligen el canal ellos mismos.
     *
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     */
    public static function withoutWhatsappMarketing(array $graph): array
    {
        return self::without($graph, fn (array $n): bool => self::isMarketingWhatsapp($n), 'whatsapp', 'email', followups: false);
    }

    public static function hasWhatsapp(string $workspaceId): bool
    {
        return DB::table('channel_accounts')->where('workspace_id', $workspaceId)->where('channel', 'whatsapp')->whereIn('status', ChannelAccount::CONNECTED)->exists();
    }

    public static function hasEmail(string $workspaceId): bool
    {
        return DB::table('channel_accounts')->where('workspace_id', $workspaceId)->where('channel', 'email')->where('provider', '!=', ChannelAccount::MAILBOX)->where('status', 'active')->exists();
    }

    /** @param  array<string, mixed>  $graph */
    private static function writesByWhatsapp(array $graph): bool
    {
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            $type = (string) ($node['type'] ?? '');
            if ($type === 'send_whatsapp' || (in_array($type, ['lead_followup', 'channel_split'], true) && in_array('whatsapp', (array) ($node['config']['channels'] ?? []), true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Claves de plantilla del grafo.
     *
     * @param  array<string, mixed>  $graph
     * @return list<string>
     */
    public static function templateKeys(array $graph): array
    {
        $keys = [];
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            $key = is_array($node) ? ($node['config']['template_key'] ?? null) : null;
            if (is_string($key) && $key !== '') {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Las claves que se instalan solas desde la biblioteca de plantillas de M08 (correo y SMS). Las de WhatsApp
     * también están en la biblioteca, pero pasan por InstallLibraryTemplate (CreateFlowFromLibrary): con el número
     * oficial necesitan la aprobación de Meta y el flujo las sigue pidiendo hasta que hay una aprobada.
     */
    public static function installable(string $key): bool
    {
        $entry = TemplateLibrary::entry($key);

        return $entry !== null && $entry['channel'] !== 'whatsapp';
    }

    /**
     * ¿Meta tiene que revisar algún texto antes de que empiece (0.84.0)? Con el número oficial, los que todavía no están aprobados
     * van a su revisión al activar y la automatización se activa sola después (CreateFlowFromLibrary, ActivateWaitingFlows).
     *
     * @param  array<string, mixed>  $graph
     */
    public static function needsApproval(array $graph, string $workspaceId): bool
    {
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            $key = ($node['type'] ?? null) === NodeTypes::SEND_WHATSAPP ? ($node['config']['template_key'] ?? null) : null;
            if (is_string($key) && TemplateRef::resolve($workspaceId, 'whatsapp', null, $key) === null) {
                return ! WhatsAppApproval::textOnly($workspaceId);
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     */
    public static function withoutWhatsapp(array $graph): array
    {
        return self::without($graph, fn (array $n): bool => ($n['type'] ?? null) === 'send_whatsapp', 'whatsapp', 'email');
    }

    /**
     * Sin los pasos de correo: quien llegaba a uno sigue por su rama «falló» o, si no tiene, por su salida normal, y
     * las divisiones por canal y el seguimiento con IA salen por WhatsApp.
     *
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     */
    public static function withoutEmail(array $graph): array
    {
        return self::without($graph, fn (array $n): bool => ($n['type'] ?? null) === 'send_email', 'email', 'whatsapp');
    }

    /**
     * @param  array<string, mixed>  $graph
     * @param  callable(array<string, mixed>): bool  $drop  los pasos que se quitan
     * @param  bool  $followups  si el seguimiento con IA deja de usar el canal
     * @return array<string, mixed>
     */
    private static function without(array $graph, callable $drop, string $channel, string $other, bool $followups = true): array
    {
        [$nodes, $edges] = self::drop($graph, $drop);

        // Las divisiones por canal dejan de ofrecer el canal que falta; el seguimiento con IA sale por el otro.
        foreach ($nodes as $i => $node) {
            if ($followups && ($node['type'] ?? null) === 'lead_followup') {
                $nodes[$i]['config']['channels'] = array_values(array_filter((array) ($node['config']['channels'] ?? []), fn ($c) => $c !== $channel)) ?: [$other];
            }
            if (($node['type'] ?? null) === 'channel_split') {
                $nodes[$i]['config']['channels'] = array_values(array_filter((array) ($node['config']['channels'] ?? []), fn ($c) => $c !== $channel));
                $edges = array_values(array_filter($edges, fn (array $e) => ! ($e['from'] === $node['id'] && ($e['branch'] ?? null) === $channel)));
            }
        }

        return self::tidy($nodes, $edges);
    }

    /**
     * Sin los pasos que diga `drop` (0.84.0: el cupón y los mensajes que lo anuncian): quien llegaba a uno sigue por su rama «falló» o,
     * si no tiene, por su salida normal. Una división por canal que quedó llevando siempre al mismo paso también se quita.
     *
     * @param  array<string, mixed>  $graph
     * @param  callable(array<string, mixed>): bool  $drop
     * @return array<string, mixed>
     */
    public static function withoutNodes(array $graph, callable $drop): array
    {
        [$nodes, $edges] = self::drop($graph, $drop);
        foreach ($nodes as $node) {
            $to = array_values(array_unique(array_column(array_filter($edges, fn (array $e) => $e['from'] === $node['id']), 'to')));
            if ($node['type'] === NodeTypes::CHANNEL_SPLIT && count($to) === 1) {
                $edges = array_values(array_filter($edges, fn (array $e) => $e['from'] !== $node['id']));
                $edges = array_map(fn (array $e) => $e['to'] === $node['id'] ? ['to' => $to[0]] + $e : $e, $edges);
            }
        }

        return self::tidy($nodes, $edges);
    }

    /**
     * @param  array<string, mixed>  $graph
     * @param  callable(array<string, mixed>): bool  $drop
     * @return array{0: list<array<string, mixed>>, 1: list<array{from: string, to: string, branch?: string}>}
     */
    private static function drop(array $graph, callable $drop): array
    {
        /** @var list<array<string, mixed>> $nodes */
        $nodes = array_values((array) ($graph['nodes'] ?? []));
        /** @var list<array{from: string, to: string, branch?: string}> $edges */
        $edges = array_values((array) ($graph['edges'] ?? []));

        foreach ($nodes as $node) {
            if (! $drop($node)) {
                continue;
            }
            $id = (string) $node['id'];
            $out = array_values(array_filter($edges, fn (array $e) => $e['from'] === $id));
            $failed = array_values(array_filter($out, fn (array $e) => ($e['branch'] ?? null) === 'failed'))[0]['to'] ?? null;
            $next = array_values(array_filter($out, fn (array $e) => ! isset($e['branch'])))[0]['to'] ?? null;
            $target = $failed ?? $next;
            $kept = [];
            foreach ($edges as $edge) {
                if ($edge['from'] === $id) {
                    continue;
                }
                if ($edge['to'] === $id) {
                    if ($target === null) {
                        continue;
                    }
                    $edge['to'] = $target;
                }
                $kept[] = $edge;
            }
            $edges = $kept;
        }

        return [array_values(array_filter($nodes, fn (array $n) => ! $drop($n))), $edges];
    }

    /**
     * Una sola arista por salida, sin lo que quedó suelto (p. ej. la espera de la respuesta por WhatsApp) ni lo que ya no lleva a
     * nada (una espera o una pregunta sin nada después: 0.84.0), con los pasos acomodados de nuevo.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<array{from: string, to: string, branch?: string}>  $edges
     * @return array<string, mixed>
     */
    private static function tidy(array $nodes, array $edges): array
    {
        $seen = [];
        $edges = array_values(array_filter($edges, function (array $e) use (&$seen) {
            $key = $e['from'].'|'.($e['branch'] ?? '');
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;

            return true;
        }));

        $reachable = ['trigger' => true];
        for ($changed = true; $changed;) {
            $changed = false;
            foreach ($edges as $edge) {
                if (isset($reachable[$edge['from']]) && ! isset($reachable[$edge['to']])) {
                    $reachable[$edge['to']] = true;
                    $changed = true;
                }
            }
        }
        $nodes = array_values(array_filter($nodes, fn (array $n) => isset($reachable[(string) $n['id']])));
        $edges = array_values(array_filter($edges, fn (array $e) => isset($reachable[$e['from']])));

        do {
            $from = array_flip(array_column($edges, 'from'));
            $idle = array_column(array_filter($nodes, fn (array $n) => in_array($n['type'], self::IDLE, true) && ! isset($from[$n['id']])), 'id');
            $nodes = array_values(array_filter($nodes, fn (array $n) => ! in_array($n['id'], $idle, true)));
            $edges = array_values(array_filter($edges, fn (array $e) => ! in_array($e['to'], $idle, true)));
        } while ($idle !== []);

        $nodes = array_map(function (array $n) {
            unset($n['position']);

            return $n;
        }, $nodes);

        return ['nodes' => LibraryGraph::layout($nodes, $edges), 'edges' => $edges];
    }

    /** Pasos que solos no hacen nada: si no llevan a otro, sobran. */
    private const IDLE = [NodeTypes::WAIT, NodeTypes::WAIT_EVENT, NodeTypes::CONDITION, NodeTypes::AB_SPLIT, NodeTypes::CHANNEL_SPLIT];
}
