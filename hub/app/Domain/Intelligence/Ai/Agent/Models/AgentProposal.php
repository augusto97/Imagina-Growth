<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un cambio que el agente con IA propone en lo que sabe (0.14.0, inteligencia.md §6.11). Nada cambia hasta que el dueño
 * elige una opción (ApplyAgentProposal).
 *
 * - `kind`: `conflict` (dos o más partes dicen cosas distintas: el dueño decide cuál vale), `duplicate` (lo mismo en
 *   varias partes: queda una), `move` (algo está en el lugar equivocado, como un dato guardado como regla) o `clarify`
 *   (una regla o una respuesta que se puede entender de dos formas). Desde la 0.38.0 también `taught`: lo que alguien del
 *   equipo que no administra la bandeja enseñó en «Entrenar» (`origin` = `training`, una sola opción). Y desde la 0.78.0
 *   `page`: una página web cambió un precio o una política y el agente la releyó solo (ReportPageChange): es un aviso con
 *   el antes y el después (`options.0.page`), no cambia nada. Desde la 0.87.0 `hidden_order`: una fuente trae un texto que
 *   intenta darle órdenes al agente (`ReportHiddenOrder`); también es un aviso (`options.0.source`).
 * - `refs`: lo que toca (`profile:<clave>`, `kns_…` pregunta frecuente o texto, `agl_…` regla, `instructions`, `chk_…`
 *   trozo de un documento o de una página, que no se cambia desde aquí). `versions` guarda la huella de cada una al
 *   proponer: si algo cambió después, la propuesta ya no aplica (`stale`).
 * - `options`: lo que puede elegir el dueño, cada una con sus cambios (`editar`, `borrar` o `crear`) y una nota opcional
 *   («actualiza el documento X»). Un choque trae una opción por cada versión.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $kind
 * @property string $impact
 * @property string $title
 * @property string|null $summary
 * @property string|null $question
 * @property list<array{label: string, note?: string, changes: list<array<string, string>>, source?: array<string, string|null>}> $options
 * @property list<string> $refs
 * @property array<string, string> $versions
 * @property string $status
 * @property int|null $chosen
 * @property string $origin
 * @property string $fingerprint
 * @property string|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentProposal extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'akp';

    /** `taught` (0.38.0): lo que enseñó en «Entrenar» alguien que no administra la bandeja, para que lo apruebe quien sí. */
    public const KINDS = ['conflict', 'duplicate', 'move', 'clarify', 'taught', 'page', self::HIDDEN_ORDER];

    /** Una fuente trae un texto que intenta darle órdenes al agente (0.87.0): un aviso, no cambia nada. */
    public const HIDDEN_ORDER = 'hidden_order';

    /** Avisos que no son un cambio de lo que sabe: no cuentan para `MAX_PENDING`. */
    public const NOTICES = ['page', self::HIDDEN_ORDER];

    public const IMPACTS = ['high', 'medium', 'low'];

    public const STATUSES = ['pending', 'applied', 'dismissed', 'stale'];

    /** Cuántas propuestas esperando como mucho: si el dueño no las revisa, no se le llenan. */
    public const MAX_PENDING = 15;

    protected $table = 'ai_agent_proposals';

    protected $fillable = ['workspace_id', 'kind', 'impact', 'title', 'summary', 'question', 'options', 'refs', 'versions', 'status', 'chosen',
        'origin', 'fingerprint', 'resolved_by', 'resolved_at'];

    protected function casts(): array
    {
        return [
            'title' => 'encrypted', 'summary' => 'encrypted', 'question' => 'encrypted', 'options' => 'encrypted:array',
            'refs' => 'array', 'versions' => 'array', 'chosen' => 'integer', 'resolved_at' => 'datetime',
        ];
    }

    /**
     * La huella de una propuesta: el tipo y lo que toca, en sus versiones (la misma sobre lo mismo no se repite).
     *
     * @param  array<string, string>  $versions
     */
    public static function fingerprintOf(string $kind, array $versions): string
    {
        ksort($versions);

        return sha1($kind.'|'.json_encode($versions));
    }
}
