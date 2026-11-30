<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Una fuente de la biblioteca del agente (modelo-de-datos.md §14, M11 «Lo que sabe»): una pregunta y respuesta, un
 * texto libre, un archivo (PDF, DOCX, TXT o MD, en el disco privado) o una página web. Se parte en trozos
 * (`knowledge_chunks`) en la cola; `status` dice si ya está lista y, si falló, `error` el motivo en palabras.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $kind faq | text | file | web
 * @property string $title
 * @property string $status processing | ready | failed
 * @property string|null $error
 * @property string|null $url
 * @property string|null $file_path
 * @property string|null $file_name
 * @property string|null $mime
 * @property int $bytes
 * @property string|null $question
 * @property string|null $body
 * @property string|null $content_hash
 * @property int $chunks_count
 * @property int $words
 * @property Carbon|null $synced_at
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class KnowledgeSource extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'kns';

    public const KINDS = ['faq', 'text', 'file', 'web'];

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    protected $table = 'knowledge_sources';

    protected $fillable = [
        'workspace_id', 'kind', 'title', 'status', 'error', 'url', 'file_path', 'file_name', 'mime', 'bytes', 'question', 'body',
        'content_hash', 'chunks_count', 'words', 'synced_at', 'created_by',
    ];

    protected $hidden = ['file_path'];

    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'chunks_count' => 'integer',
            'words' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    /** @return HasMany<KnowledgeChunk, $this> */
    public function chunks(): HasMany
    {
        return $this->hasMany(KnowledgeChunk::class, 'source_id');
    }

    /** Lo que se vuelve a leer al re-sincronizar: el archivo guardado o la página. */
    public function canResync(): bool
    {
        return in_array($this->kind, ['file', 'web'], true);
    }
}
