<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\HiddenOrders;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Support\UntrustedText;

/**
 * El único punto por donde pasa lo que devuelve **cualquier** herramienta del agente antes de llegar a la IA (0.87.0,
 * docs/diseno/agente-pregunta-equipo.md §7): `AgentToolbox::for` envuelve aquí todas las del turno, también las que se agreguen
 * después. Los datos llegan; el pedazo que le da órdenes, no, y a quien administra le llega un aviso por fuente (`HiddenOrders`).
 *
 * Quedan afuera las que traen lo que escribió el equipo, que sí se sigue (`TEAM`), y la biblioteca, que se limpia fuente por fuente en
 * el buscador (`KnowledgeHits`): una pregunta frecuente la escribió el negocio y una página, no siempre.
 */
final class UntrustedResults
{
    /** Lo que devuelven lo escribió una persona del negocio (un procedimiento, su respuesta a una pregunta de la IA). */
    private const TEAM = ['open_procedure', 'ask_team'];

    private const CLEANED_AT_SOURCE = ['search_knowledge'];

    /**
     * @param  list<AiTool>  $tools
     * @return list<AiTool>
     */
    public static function guard(AgentRun $run, array $tools): array
    {
        return array_map(function (AiTool $tool) use ($run): AiTool {
            if (in_array($tool->name, [...self::TEAM, ...self::CLEANED_AT_SOURCE], true)) {
                return $tool;
            }

            return new AiTool($tool->name, $tool->description, $tool->inputSchema, function (array $in) use ($run, $tool): array {
                $orders = [];
                $result = (array) UntrustedText::data(($tool->handler)($in), $orders);
                foreach ($orders as $order) {
                    HiddenOrders::found($run->workspace->id, ['text' => $order['text']] + self::source($run, $tool->name, $result, explode('.', $order['path'])));
                }

                return $result;
            }, $tool->strict);
        }, $tools);
    }

    /**
     * De dónde salió, para el aviso: el sistema del negocio, una reseña, la ficha de un producto o una de sus preguntas. Lo más cerca
     * que se pueda en el resultado; si no se sabe, la tienda.
     *
     * @param  array<string, mixed>  $result  ya limpio
     * @param  list<string>  $path
     * @return array{type: string, ref: string, name: string, url: string|null}
     */
    private static function source(AgentRun $run, string $tool, array $result, array $path): array
    {
        if (str_starts_with($tool, AgentAction::TOOL_PREFIX)) {
            $key = substr($tool, strlen(AgentAction::TOOL_PREFIX));

            return ['type' => 'system', 'ref' => $key, 'url' => null,
                'name' => (string) AgentAction::query()->where('workspace_id', $run->workspace->id)->where('key', $key)->value('name')];
        }
        $item = [];
        $at = $result;
        foreach ($path as $step) {
            $at = is_array($at) ? $at[$step] ?? null : null;
            if (is_array($at) && ! array_is_list($at) && (isset($at['product_id']) || isset($at['name']) || isset($at['product']))) {
                $item = $at;
            }
        }
        $text = fn (string ...$keys): string => (string) collect($keys)->map(fn (string $k) => $item[$k] ?? $result[$k] ?? null)->first(fn ($v) => is_scalar($v) && trim((string) $v) !== '', '');
        $review = str_contains($tool, 'review');
        $id = $text('product_id');
        $name = $text('product', 'product_name', 'name');
        $url = $text('url', 'permalink');

        return [
            'type' => $review ? 'review' : ($id === '' ? 'store' : (in_array('faq', $path, true) ? 'question' : 'product')),
            'ref' => ($run->site->id ?? '').':'.($id !== '' ? $id : $tool.':'.$name),
            'name' => mb_substr($name, 0, 120),
            'url' => str_starts_with($url, 'https://') || str_starts_with($url, 'http://') ? $url : null,
        ];
    }
}
