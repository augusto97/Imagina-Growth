<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Un tema de las conversaciones (0.18.0, inteligencia.md §6.15): «Costo del envío», «Cambio de talla». Lo pone la IA al
 * calificar cada chat, reutilizando los que ya existen; los que se escriben parecido se unen solos (`slug`) y el dueño
 * puede unir dos (`merged_into_id`). Sin datos de clientes: es una etiqueta del negocio.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $slug
 * @property string|null $merged_into_id
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ConversationTopic extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'act';

    public const NAME_MAX = 80;

    /** Palabras que no distinguen un tema de otro («el costo del envío» = «costo envío»). */
    private const STOP = ['de', 'del', 'la', 'el', 'los', 'las', 'un', 'una', 'y', 'o', 'en', 'por', 'para', 'con', 'sin', 'a', 'al', 'que', 'se', 'su', 'sus', 'mi', 'tu'];

    protected $table = 'ai_conversation_topics';

    protected $fillable = ['workspace_id', 'name', 'slug', 'merged_into_id', 'last_seen_at'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    /**
     * La forma de comparar dos nombres de tema: sin tildes ni mayúsculas, sin palabras vacías, con los plurales recortados
     * y en orden alfabético («Costos de envíos» = «envío costo»).
     */
    public static function slugOf(string $name): string
    {
        $words = preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($words as $w) {
            if (in_array($w, self::STOP, true)) {
                continue;
            }
            if (strlen($w) > 4 && str_ends_with($w, 'es')) {
                $w = substr($w, 0, -2);
            } elseif (strlen($w) > 3 && str_ends_with($w, 's')) {
                $w = substr($w, 0, -1);
            }
            $out[$w] = true;
        }
        $keys = array_map('strval', array_keys($out));
        sort($keys);

        return Str::limit(implode('-', $keys), 80, '');
    }

    /** El nombre limpio para guardar: una línea, la primera en mayúscula, sin punto final. */
    public static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), " .\t\n\r\0\x0B");

        return Str::ucfirst(mb_substr($name, 0, self::NAME_MAX));
    }
}
