<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un trozo de una fuente (~300 palabras, con el título de su sección). `text` es lo que lee el agente;
 * `search_text` la misma frase normalizada (`KnowledgeText::normalize`: minúsculas, sin tildes, plurales recortados)
 * con índice FULLTEXT, para que «envíos a Medellín» encuentre «envio medellin».
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $source_id
 * @property int $position
 * @property string|null $heading
 * @property string $text
 * @property string $search_text
 * @property int $tokens
 * @property Carbon|null $created_at
 */
class KnowledgeChunk extends Model
{
    use BelongsToWorkspace;

    protected $table = 'knowledge_chunks';

    protected $fillable = ['workspace_id', 'source_id', 'position', 'heading', 'text', 'search_text', 'tokens'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'tokens' => 'integer'];
    }
}
