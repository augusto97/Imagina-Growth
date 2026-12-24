<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Models;

use App\Domain\Knowledge\Support\KnowledgePhoto;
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
 * Desde la 0.87.0 un archivo también puede ser una foto (JPG, PNG o WebP): no se lee sola, `body` es «Qué trae» y es lo que el
 * agente sabe de ella. Un PDF o una foto con `sendable` le puede llegar a cualquier cliente (`Support/SendableFiles`).
 *
 * Desde la 0.91.0 una pregunta o un texto se puede mostrar en la página de ayuda (`public_*`): los escribe `HelpPage\Actions\PublishHelpItems` y si
 * está a la vista lo dice `HelpPage\Support\HelpItems`, nunca `public_at` a secas.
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
 * @property bool $sendable el agente puede mandar el archivo a los clientes
 * @property string|null $send_when cuándo mandarlo, en palabras del negocio
 * @property string|null $send_name con qué nombre le llega al cliente
 * @property string|null $content_hash
 * @property int $chunks_count
 * @property int $words
 * @property Carbon|null $synced_at
 * @property string|null $created_by
 * @property Carbon|null $public_at desde cuándo la eligieron para la página de ayuda
 * @property string|null $public_topic su tema en la página
 * @property string|null $public_slug el final de su dirección; no cambia
 * @property array<int, string>|null $public_checked las huellas de lo que parecía interno y alguien ya leyó
 * @property bool $from_chat salió de un chat con un cliente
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
        'sendable', 'send_when', 'send_name', 'content_hash', 'chunks_count', 'words', 'synced_at', 'created_by',
    ];

    protected $attributes = ['sendable' => false, 'from_chat' => false];

    protected $hidden = ['file_path'];

    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'sendable' => 'boolean',
            'chunks_count' => 'integer',
            'words' => 'integer',
            'synced_at' => 'datetime',
            'public_at' => 'datetime',
            'public_checked' => 'array',
            'from_chat' => 'boolean',
        ];
    }

    /** @return HasMany<KnowledgeChunk, $this> */
    public function chunks(): HasMany
    {
        return $this->hasMany(KnowledgeChunk::class, 'source_id');
    }

    /** Lo que se vuelve a leer al re-sincronizar: el archivo guardado o la página. De una foto no hay nada que leer. */
    public function canResync(): bool
    {
        return in_array($this->kind, ['file', 'web'], true) && ! $this->isPhoto();
    }

    /** Una foto (0.87.0): lo que el agente sabe de ella está en `body`. */
    public function isPhoto(): bool
    {
        return $this->kind === 'file' && KnowledgePhoto::is((string) pathinfo((string) $this->file_name, PATHINFO_EXTENSION));
    }
}
