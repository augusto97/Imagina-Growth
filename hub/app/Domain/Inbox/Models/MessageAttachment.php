<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Un archivo de un mensaje (imagen, audio, video, documento, sticker): sus datos y dónde quedó guardado (`InboxMedia`). Un correo puede traer
 * varios, con su nombre (0.96.0, `Email\Mailbox\MailFiles`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $message_id
 * @property string $kind
 * @property string|null $mime
 * @property string|null $provider_media_id
 * @property string|null $caption
 * @property string|null $name cómo se llama, si viene de un correo (cifrado)
 * @property string|null $content_id cómo lo llama el texto del correo («cid:logo»)
 * @property bool $inline sale dentro del texto del correo (el logo de una firma): no es un archivo que haya que ver aparte
 */
class MessageAttachment extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'att';

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'message_id', 'kind', 'mime', 'size', 'disk_path', 'provider_media_id', 'caption', 'created_at', 'name', 'content_id', 'inline'];

    protected function casts(): array
    {
        return ['caption' => 'encrypted', 'name' => 'encrypted', 'inline' => 'boolean'];
    }
}
