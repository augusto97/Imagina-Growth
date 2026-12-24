<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use Illuminate\Support\HtmlString;

/** El texto de un WhatsApp con el formato que muestra el celular (*negrita*, _cursiva_, ~tachado~, ```letra fija``` y enlaces), ya escapado (0.94.0). */
final class WhatsAppHtml
{
    /** Guardan el lugar de un enlace mientras se busca el formato: sus guiones bajos no son cursivas. */
    private const OPEN = "\u{E000}";

    private const CLOSE = "\u{E001}";

    public static function of(string $text): HtmlString
    {
        $links = [];
        $text = (string) preg_replace_callback('#https?://[^\s<>"«»]*[^\s<>"«».,;:!?)\]\'*_~]#u', function (array $m) use (&$links): string {
            $links[] = $m[0];

            return self::OPEN.(count($links) - 1).self::CLOSE;
        }, str_replace([self::OPEN, self::CLOSE], '', $text));
        $html = (string) preg_replace('/```(.+?)```/su', '<code>$1</code>', e($text));
        foreach (['*' => 'strong', '_' => 'em', '~' => 's'] as $mark => $tag) {
            $m = preg_quote($mark, '/');
            $html = (string) preg_replace('/(?<![\p{L}\p{N}'.$m.'])'.$m.'(?=\S)([^\n'.$m.']+?)(?<=\S)'.$m.'(?![\p{L}\p{N}'.$m.'])/u', "<$tag>$1</$tag>", $html);
        }

        return new HtmlString((string) preg_replace_callback('/'.self::OPEN.'(\d+)'.self::CLOSE.'/u', function (array $m) use ($links): string {
            $url = e($links[(int) $m[1]] ?? '');

            return '<a href="'.$url.'" target="_blank" rel="noopener noreferrer nofollow">'.$url.'</a>';
        }, $html));
    }
}
