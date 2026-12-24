<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Intelligence\Ai\Copilot\ContentWriter;
use App\Domain\Intelligence\Ai\Copilot\Support\CopilotFailed;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Templates\Liquid\LiquidSandbox;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El otro asunto para el correo que casi nadie abre (0.89.0). Lo escribe la IA con las reglas de siempre (`ContentWriter`: sin cifras que no estén
 * en el de ahora) y aquí se revisa que se pueda enviar: otro texto, corto, y solo con los datos que el correo ya usa.
 */
final class SubjectWriter
{
    private const MAX = 90;

    public function __construct(private readonly ContentWriter $writer, private readonly LiquidSandbox $liquid) {}

    /** Null sin IA, sin saldo o si nada de lo que escribió sirve: esa semana se propone otra cosa. */
    public function write(Workspace $workspace, Template $template): ?string
    {
        $current = trim((string) $template->subject);
        try {
            $variants = $this->writer->variants($workspace, null, $current, 'subject', 3)['variants'];
        } catch (AiUnavailable|CopilotFailed) {
            return null;
        }
        $known = [...self::data(implode(' ', [$current, (string) $template->preheader, (string) $template->body_html])), 'contacto.nombre', 'tienda.nombre'];
        foreach ($variants as $subject) {
            $subject = (string) preg_replace(['/\s+/u', '/^[\s"\'«»“”]+|[\s"\'«»“”]+$/u'], [' ', ''], $subject);
            if ($subject !== '' && mb_strlen($subject) <= self::MAX && mb_strtolower($subject) !== mb_strtolower($current) && $this->liquid->syntaxError($subject) === null && array_diff(self::data($subject), $known) === []) {
                return $subject;
            }
        }

        return null;
    }

    /** @return list<string> los datos que nombra un texto (`contacto.nombre`), también dentro de un «si» */
    private static function data(string $text): array
    {
        preg_match_all('/\{[{%](.*?)[%}]\}/su', $text, $blocks);
        preg_match_all('/\b[a-z_]+(?:\.[a-z0-9_]+)+/u', implode(' ', (array) preg_replace('/"[^"]*"|\'[^\']*\'/u', '', $blocks[1])), $found);

        return array_values(array_unique($found[0]));
    }
}
