<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Los leads que el equipo agregó desde el chat de la web quedaron como «creados a mano» porque ese origen no existía
 * (0.76.0): pasan a `web_chat`. Se reconocen por la fuente que guardó «Agregar al embudo» (`source.channel`), que no
 * cambia; por eso también se puede deshacer.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('manual', 'web_chat', fn (Builder $q) => $q->whereRaw("JSON_VALUE(source, '$.channel') = 'web_chat'"));
    }

    public function down(): void
    {
        $this->rename('web_chat', 'manual', fn (Builder $q) => $q);
    }

    /** Por espacio de trabajo y por partes: una tabla grande no queda bloqueada. */
    private function rename(string $from, string $to, Closure $only): void
    {
        foreach (DB::table('workspaces')->orderBy('id')->pluck('id') as $workspaceId) {
            $only(DB::table('leads')->where('workspace_id', $workspaceId)->where('origin', $from))->select('id')
                ->chunkById(500, function ($leads) use ($to): void {
                    DB::table('leads')->whereIn('id', $leads->pluck('id')->all())->update(['origin' => $to]);
                });
        }
    }
};
