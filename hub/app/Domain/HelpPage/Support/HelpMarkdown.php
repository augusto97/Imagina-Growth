<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Knowledge\Support\KnowledgeText;
use Illuminate\Support\Str;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerHelper;

/**
 * **La** forma de pintar una respuesta en la página de ayuda (0.91.0): el Markdown de los correos de la app (CommonMark), sin nada de HTML ajeno. Lo
 * que alguien escriba entre `<` y `>` se ve como texto; un enlace solo va a la web, a un correo o a un teléfono; y una imagen de otro lado es un
 * enlace, para no cargar nada de afuera. Está hecho para lo que escribe una persona que no sabe qué es Markdown: cada renglón es un renglón, las
 * viñetas pegadas de otro programa son una lista y `*algo*` es negrilla, como en WhatsApp (`HelpMarkdownParts`).
 *
 * @phpstan-type Toc list<array{id: string, text: string, level: int}>
 */
final class HelpMarkdown
{
    /** Con menos títulos, una lista de contenido estorba. */
    private const TOC_FROM = 3;

    private static ?MarkdownConverter $converter = null;

    /** @var Toc los títulos del texto que se está pintando */
    private static array $toc = [];

    /** El de la página, para no repetirlo: muchos textos empiezan con su propio título. */
    private static string $title = '';

    public static function html(string $text): string
    {
        return self::render($text)['html'];
    }

    /** @return array{html: string, toc: Toc} */
    public static function render(string $text, string $title = ''): array
    {
        self::$toc = [];
        self::$title = KnowledgeText::normalize($title);
        $html = trim((self::$converter ??= self::converter())->convert(self::prepare($text))->getContent());

        return ['html' => $html, 'toc' => count(self::$toc) >= self::TOC_FROM ? self::$toc : []];
    }

    private static function converter(): MarkdownConverter
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 12,
            'max_delimiters_per_line' => 400,
            'renderer' => ['soft_break' => "<br>\n"],
            'autolink' => ['allowed_protocols' => ['https', 'http'], 'default_protocol' => 'https'],
            'external_link' => ['internal_hosts' => [], 'open_in_new_window' => false, 'nofollow' => 'external', 'noopener' => 'external', 'noreferrer' => 'external'],
            'table' => [
                'wrap' => ['enabled' => true, 'tag' => 'div', 'attributes' => ['class' => 'scroll', 'role' => 'region', 'tabindex' => '0', 'aria-label' => (string) __('Tabla')]],
                'alignment_attributes' => ['left' => [], 'center' => ['class' => 'mid'], 'right' => ['class' => 'num']],
            ],
        ]);
        foreach ([new HelpMarkdownParts, new AutolinkExtension, new ExternalLinkExtension, new StrikethroughExtension, new TableExtension] as $extension) {
            $environment->addExtension($extension);
        }
        $environment->addEventListener(DocumentParsedEvent::class, self::settle(...));

        return new MarkdownConverter($environment);
    }

    /** Los títulos quedan debajo del de la página, con su ancla, y los enlaces llevan a algún lado o no son enlaces. */
    private static function settle(DocumentParsedEvent $event): void
    {
        $document = $event->getDocument();
        $first = $document->firstChild();
        if ($first !== null && self::$title !== '' && KnowledgeText::normalize(StringContainerHelper::getChildText($first)) === self::$title) {
            $first->detach();
        }
        $used = [];
        $nodes = iterator_to_array($document->iterator(), false);
        $levels = array_map(fn (Node $n): int => $n instanceof Heading ? $n->getLevel() : 7, $nodes);
        // El título de la página es el único de primer nivel, y los de adentro empiezan en el segundo aunque el texto empiece en el tercero.
        $shift = 2 - min([7, ...$levels]);
        foreach ($nodes as $node) {
            if ($node instanceof Link) {
                self::link($node);
            } elseif ($node instanceof Heading) {
                $title = trim(StringContainerHelper::getChildText($node));
                if ($title === '') {
                    $node->detach();

                    continue;
                }
                $node->setLevel(max(2, min(6, $node->getLevel() + $shift)));
                $id = $base = HelpSlug::from($title);
                for ($n = 2; isset($used[$id]); $n++) {
                    $id = $base.'-'.$n;
                }
                $used[$id] = true;
                $node->data->set('attributes/id', $id);
                if ($node->getLevel() <= 3) {
                    self::$toc[] = ['id' => $id, 'text' => $title, 'level' => $node->getLevel()];
                }
            }
        }
    }

    /** Solo la web, un correo, un teléfono o una parte del mismo texto. Una dirección a medias («/carta») abriría una página de la plataforma. */
    private static function link(Link $link): void
    {
        $url = trim($link->getUrl());
        if (preg_match('~^(?:https?://|mailto:|tel:|#[\w-])~i', $url) === 1) {
            return;
        }
        if (preg_match('~^(?:[a-z0-9-]+\.)+[a-z]{2,}(?:[/?\#]|$)~i', $url) === 1) {
            $link->setUrl('https://'.$url);

            return;
        }
        foreach (iterator_to_array($link->children(), false) as $child) {
            $link->insertBefore($child);
        }
        $link->detach();
    }

    /** El texto sin marcas, en un solo renglón: para los resultados, la descripción y los datos para Google. */
    public static function plain(string $text): string
    {
        return self::flat(self::html($text));
    }

    /** El resumen de una lista: lo que cuenta en prosa, sin los títulos ni las celdas de una tabla pegadas. Si solo tiene eso, todo. */
    public static function lead(string $text, int $max): string
    {
        return self::texts($text, $max)[1];
    }

    /** @return array{0: string, 1: string} el texto completo y su resumen, leyendo el Markdown una sola vez */
    public static function texts(string $text, int $max): array
    {
        $html = self::html($text);
        $plain = self::flat($html);
        $prose = self::flat((string) preg_replace('~<(h[1-6]|table|pre)\b.*?</\1>~s', ' ', $html));

        return [$plain, self::cut($prose !== '' ? $prose : $plain, $max)];
    }

    private static function flat(string $html): string
    {
        $html = (string) preg_replace('~</?(?:p|div|li|ul|ol|h\d|table|thead|tbody|tr|th|td|blockquote|pre|hr|br)\b[^>]*>~', ' ', $html);

        return Str::squish(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Un texto ya sin marcas, cortado en una palabra. */
    public static function cut(string $plain, int $max): string
    {
        if (mb_strlen($plain) <= $max) {
            return $plain;
        }
        $cut = mb_substr($plain, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > $max / 2 ? mb_substr($cut, 0, $space) : $cut, " \t,.;:¿¡(«-").'…';
    }

    /** Las viñetas de Word o de WhatsApp como las de Markdown, y las imágenes como enlaces. */
    private static function prepare(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}", "\u{2028}"], ["\n", "\n", ' ', "\n"], mb_scrub($text));
        $text = (string) preg_replace('/^[ \t]*[•·▪◦●‣∙–—][ \t]+/mu', '- ', $text);
        // Una raya debajo de un renglón es para separar; en Markdown lo volvería un título enorme.
        $text = (string) preg_replace('/(?<=\S)[ \t]*\n[ \t]*(?:-{3,}|={3,}|_{3,}|\*{3,})[ \t]*(?=\n|\z)/u', "\n\n---\n", $text);

        return (string) preg_replace_callback('/!\[([^\]\n]{0,300})\]\(/u', fn (array $m): string => '['.(trim($m[1]) !== '' ? $m[1] : __('Ver imagen')).'](', $text);
    }
}
