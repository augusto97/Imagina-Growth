<?php

declare(strict_types=1);

namespace App\Domain\Segments\Queries;

use App\Domain\Flows\Models\Flow;
use App\Domain\Segments\Compiler\CompileContext;
use App\Domain\Segments\Compiler\SegmentCompiler;
use App\Domain\Segments\Compiler\SegmentTimeout;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Lo que haría cambiar las condiciones de un grupo que arranca automatizaciones (0.84.0, K27): cuántas personas entran y
 * cuántas salen en ese momento, y qué automatizaciones encendidas arrancan por eso. La pantalla lo pregunta antes de guardar.
 * Sin automatizaciones que dependan del grupo no se calcula nada.
 */
final class SegmentChange
{
    public function __construct(private readonly SegmentCompiler $compiler) {}

    /**
     * @param  array<string, mixed>  $ast  validado
     * @return array{entering: int, leaving: int, flows: list<array{id: string, name: string, on: string}>}
     */
    public function handle(Workspace $workspace, Segment $segment, array $ast): array
    {
        $flows = self::flows($segment);
        if ($flows === []) {
            return ['entering' => 0, 'leaving' => 0, 'flows' => []];
        }
        $ctx = new CompileContext($workspace, timeoutSeconds: 10);
        DB::statement('SET SESSION max_statement_time = '.$ctx->timeoutSeconds);
        try {
            [$now, $members] = $ctx->materializeIds($this->compiler->query($ast, $ctx));
            $current = fn () => DB::table('segment_memberships as m')->where('m.workspace_id', $workspace->id)->where('m.segment_id', $segment->id);
            $stay = $current()->join($now.' as n', 'n.contact_id', '=', 'm.contact_id')->count();

            return ['entering' => $members - $stay, 'leaving' => $current()->count() - $stay, 'flows' => $flows];
        } catch (QueryException $e) {
            throw SegmentTimeout::looksLike($e) ? new SegmentTimeout($e) : $e;
        } finally {
            DB::statement('SET SESSION max_statement_time = 0');
            $ctx->cleanup();
        }
    }

    /** @return list<array{id: string, name: string, on: string}> las encendidas que arrancan al entrar o salir de este grupo */
    private static function flows(Segment $segment): array
    {
        $flows = [];
        $rows = Flow::query()->where('status', Flow::ACTIVE)->where('trigger', 'like', '%"'.$segment->publicId().'"%')->orderBy('name')->get(['id', 'name', 'trigger']);
        foreach ($rows as $flow) {
            $trigger = (array) $flow->trigger;
            if (($trigger['type'] ?? null) === 'segment' && ($trigger['segment_id'] ?? null) === $segment->publicId()) {
                $flows[] = ['id' => PrefixedId::encode(Flow::ID_PREFIX, $flow->id), 'name' => $flow->name, 'on' => ($trigger['on'] ?? 'entered') === 'exited' ? 'exited' : 'entered'];
            }
        }

        return $flows;
    }
}
