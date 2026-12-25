<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Reader;

use App\Domain\Commerce\Feed\FeedProblem;
use Generator;

/**
 * Qué archivo es y sus productos, uno por uno (0.95.0, docs/diseno/en-cualquier-web.md §4). Lo reconoce por lo que trae, no por su nombre ni por lo
 * que diga el servidor: el XML de Google (RSS o Atom), el de las colecciones de Shopify, y el texto separado por tabuladores o por comas.
 *
 * Los datos salen tal como vienen (`FeedFields`), sin entenderlos: qué precio es «15.000» o si hay existencias lo dice quien arma el catálogo. En
 * el de Shopify cada variante sale como un producto con su `group`, igual que en los de Google, y su nombre en `variant`.
 */
final class FeedItems
{
    public const GOOGLE_XML = 'google_xml';

    public const GOOGLE_TEXT = 'google_text';

    public const SHOPIFY = 'shopify';

    /** Cada talla o color cuenta como uno: así vienen en el archivo. */
    public const MAX_ITEMS = 50_000;

    /** Hasta dónde se busca dónde empieza el XML: lo que va antes son comentarios. */
    private const PROLOG = 262_144;

    private function __construct(private readonly string $path, public readonly string $format, private readonly int $most) {}

    /**
     * @param  string  $path  ya listo por `PlainFile`
     *
     * @throws FeedProblem
     */
    public static function open(string $path, int $most = self::MAX_ITEMS): self
    {
        $start = ltrim((string) file_get_contents($path, false, null, 0, self::PROLOG));

        return new self($path, match (true) {
            $start === '' => throw new FeedProblem('empty'),
            $start[0] === '<' => self::xml($start),
            in_array($start[0], ['{', '['], true) => throw new FeedProblem('unknown_format'),
            default => self::GOOGLE_TEXT,
        }, $most);
    }

    /**
     * @return Generator<int, array<string, string>>
     *
     * @throws FeedProblem si está cortado, no trae productos o trae demasiados
     */
    public function each(): Generator
    {
        $n = 0;
        foreach ($this->format === self::GOOGLE_TEXT ? (new TextItems($this->path))->each() : (new XmlItems($this->path, $this->format === self::SHOPIFY))->each() as $item) {
            if (++$n > $this->most) {
                throw new FeedProblem('too_many', ['max' => $this->most]);
            }
            yield $item;
        }
        if ($n === 0) {
            throw new FeedProblem('empty');
        }
    }

    /**
     * Cuál XML es, por su primera etiqueta. Un `<!DOCTYPE` no hace falta en ninguno: trae las definiciones con las que un archivo se multiplica
     * en memoria o lee otro del servidor, así que con él no se abre. En una página, es que el enlace no era el del archivo.
     */
    private static function xml(string $start): string
    {
        $rest = $start;
        while (preg_match('/^(?:\s+|<\?.*?\?>|<!--.*?-->)/s', $rest, $m) === 1) {
            $rest = substr($rest, strlen($m[0]));
        }
        if (preg_match('/^<!DOCTYPE\s+html\b/i', $rest) === 1) {
            throw new FeedProblem('page');
        }
        if (preg_match('/^<!/', $rest) === 1) {
            throw new FeedProblem('unsafe_file');
        }
        if (preg_match('/^<([\w:.-]+)([^>]*)>/', $rest, $m) !== 1) {
            throw new FeedProblem('unknown_format');
        }

        return match (true) {
            in_array(strtolower($m[1]), ['html', 'head', 'body', 'script', 'meta', 'div'], true) => throw new FeedProblem('page'),
            ! in_array(strtolower($m[1]), ['rss', 'feed', 'rdf:rdf', 'channel'], true) => throw new FeedProblem('unknown_format'),
            str_contains($m[2], 'jadedpixel.com/-/spec/shopify') => self::SHOPIFY,
            default => self::GOOGLE_XML,
        };
    }
}
