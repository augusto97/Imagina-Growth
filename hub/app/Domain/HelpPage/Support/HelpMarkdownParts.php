<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\CommonMark\Delimiter\Processor\EmphasisDelimiterProcessor;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\CommonMark\Parser\Block\BlockQuoteStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\FencedCodeStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\HeadingStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\ListBlockStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\ThematicBreakStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\AutolinkParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\BacktickParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\CloseBracketParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\EntityParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\EscapableParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\OpenBracketParser;
use League\CommonMark\Extension\CommonMark\Renderer\Block\BlockQuoteRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\FencedCodeRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\HeadingRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ListBlockRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ListItemRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ThematicBreakRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\CodeRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\LinkRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\StrongRenderer;
use League\CommonMark\Extension\ConfigurableExtensionInterface;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Inline\NewlineParser;
use League\CommonMark\Renderer\Block\DocumentRenderer;
use League\CommonMark\Renderer\Block\ParagraphRenderer;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\Inline\NewlineRenderer;
use League\CommonMark\Renderer\Inline\TextRenderer;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\Config\ConfigurationBuilderInterface;
use Nette\Schema\Expect;

/**
 * Las piezas del Markdown de `HelpMarkdown`: las de siempre menos tres. Sin las dos del HTML, un `<div>` no existe y se ve como texto (con ellas
 * y `escape`, el renglón entero quedaba sin formato); sin la del código por sangría, un texto pegado con espacios no sale en letra de máquina; y
 * sin la de las imágenes, nada se carga de afuera. `*algo*` es negrilla y `_algo_`, cursiva, como en WhatsApp.
 */
final class HelpMarkdownParts implements ConfigurableExtensionInterface, NodeRendererInterface
{
    /** Lo que esas piezas leen de la configuración; en la librería lo declara el conjunto completo, que aquí no se usa. */
    public function configureSchema(ConfigurationBuilderInterface $builder): void
    {
        $builder->addSchema('commonmark', Expect::structure([
            'enable_strong' => Expect::bool(true),
            'enable_em' => Expect::bool(true),
            'unordered_list_markers' => Expect::listOf('string')->min(1)->default(['*', '+', '-'])->mergeDefaults(false),
        ]));
    }

    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment
            ->addBlockStartParser(new BlockQuoteStartParser, 70)
            ->addBlockStartParser(new HeadingStartParser, 60)
            ->addBlockStartParser(new FencedCodeStartParser, 50)
            ->addBlockStartParser(new ThematicBreakStartParser, 20)
            ->addBlockStartParser(new ListBlockStartParser, 10)
            ->addInlineParser(new NewlineParser, 200)
            ->addInlineParser(new BacktickParser, 150)
            ->addInlineParser(new EscapableParser, 80)
            ->addInlineParser(new EntityParser, 70)
            ->addInlineParser(new AutolinkParser, 50)
            ->addInlineParser(new CloseBracketParser, 30)
            ->addInlineParser(new OpenBracketParser, 20)
            ->addRenderer(BlockQuote::class, new BlockQuoteRenderer)
            ->addRenderer(Document::class, new DocumentRenderer)
            ->addRenderer(FencedCode::class, new FencedCodeRenderer)
            ->addRenderer(Heading::class, new HeadingRenderer)
            ->addRenderer(ListBlock::class, new ListBlockRenderer)
            ->addRenderer(ListItem::class, new ListItemRenderer)
            ->addRenderer(Paragraph::class, new ParagraphRenderer)
            ->addRenderer(ThematicBreak::class, new ThematicBreakRenderer)
            ->addRenderer(Code::class, new CodeRenderer)
            ->addRenderer(Emphasis::class, $this)
            ->addRenderer(Link::class, new LinkRenderer)
            ->addRenderer(Newline::class, new NewlineRenderer)
            ->addRenderer(Strong::class, new StrongRenderer)
            ->addRenderer(Text::class, new TextRenderer)
            ->addDelimiterProcessor(new EmphasisDelimiterProcessor('*'))
            ->addDelimiterProcessor(new EmphasisDelimiterProcessor('_'));
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement
    {
        return new HtmlElement($node instanceof Emphasis && $node->getOpeningDelimiter() === '*' ? 'strong' : 'em', [], $childRenderer->renderNodes($node->children()));
    }
}
