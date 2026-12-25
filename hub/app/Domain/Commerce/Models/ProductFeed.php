<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Models;

use App\Domain\Sites\Models\Site;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * El archivo de donde salen los productos de una web (0.95.0, docs/diseno/en-cualquier-web.md §4). `active` es el que está en uso; `draft`, uno que
 * alguien está mirando antes de usarlo; `removed`, uno que se quitó y todavía se puede deshacer.
 *
 * El enlace puede traer una clave: se guarda cifrado, sale recortado (`FeedUrl::short`) y nunca va a un registro.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $site_id
 * @property string|null $user_id
 * @property string $status
 * @property string $source url o file
 * @property string|null $url
 * @property string|null $filename
 * @property string|null $format
 * @property array<string, mixed>|null $answers
 * @property array<string, mixed>|null $look
 * @property string|null $task
 * @property Carbon|null $task_at
 * @property int|null $next_page por cuál página va, si viene en muchas
 * @property string|null $etag
 * @property string|null $last_modified
 * @property string|null $file_hash
 * @property int $products
 * @property Carbon|null $data_at de cuándo es el dato
 * @property Carbon|null $changed_at
 * @property Carbon|null $next_at
 * @property Carbon|null $offer_at
 * @property int $failures
 * @property array{reason: string, params: array<string, int|string|null>, at: string}|null $problem
 * @property array<string, mixed>|null $question
 * @property Carbon|null $alerted_at
 * @property list<array<string, mixed>>|null $history
 * @property Carbon|null $removed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Site|null $site
 */
class ProductFeed extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'pfd';

    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const REMOVED = 'removed';

    /** Días para deshacer después de quitarlo. */
    public const UNDO_DAYS = 7;

    protected $guarded = [];

    protected $hidden = ['url', 'etag', 'last_modified'];

    protected function casts(): array
    {
        return [
            'url' => 'encrypted', 'answers' => 'array', 'look' => 'array', 'problem' => 'array', 'question' => 'array', 'history' => 'array', 'products' => 'integer', 'failures' => 'integer', 'next_page' => 'integer',
            'task_at' => 'datetime', 'data_at' => 'datetime', 'changed_at' => 'datetime', 'next_at' => 'datetime', 'offer_at' => 'datetime', 'alerted_at' => 'datetime', 'removed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withoutGlobalScopes();
    }

    /** El que está en uso en esa web. */
    public static function activeFor(Site $site): ?self
    {
        return self::query()->withoutGlobalScopes()->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->where('status', self::ACTIVE)->first();
    }

    public static function draftFor(Site $site): ?self
    {
        return self::query()->withoutGlobalScopes()->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->where('status', self::DRAFT)->latest('id')->first();
    }
}
