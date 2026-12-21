<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Error\SyntaxError;
use Twig\Node\Expression\Binary\SetBinary;
use Twig\Node\Node;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;

/**
 * {% name params %} … {% endname %} for a Couch tag. Parameters are `name=expression` or a bare
 * expression, separated by spaces or commas.
 */
final class TagTokenParser extends AbstractTokenParser
{
    /**
     * @param string $written The name as written in the template (may carry the cms_ prefix)
     * @param string $tag     The Couch tag it stands for
     */
    public function __construct(private readonly string $written, private readonly string $tag) {}

    public function parse(Token $token): Node
    {
        $stream = $this->parser->getStream();
        $arguments = [];
        while (!$stream->test(Token::BLOCK_END_TYPE)) {
            if ($stream->nextIf(Token::SPREAD_TYPE) !== null) {
                $arguments[] = [TagTree::SPREAD, $this->parser->parseExpression()];
                $stream->nextIf(Token::PUNCTUATION_TYPE, ',');

                continue;
            }
            $expr = $this->parser->parseExpression();
            $name = null;
            if ($expr instanceof SetBinary) {
                $left = $expr->getNode('left');
                $name = $left->hasAttribute('name') ? $left->getAttribute('name') : null;
                if (!is_string($name)) {
                    throw new SyntaxError(sprintf('A parameter of "%s" has no usable name.', $this->written), $token->getLine(), $stream->getSourceContext());
                }
                $expr = $expr->getNode('right');
            }
            $arguments[] = [$name, $expr];
            $stream->nextIf(Token::PUNCTUATION_TYPE, ',');
        }
        $stream->expect(Token::BLOCK_END_TYPE);

        $end = 'end' . $this->written;
        $body = $this->parser->subparse(static fn(Token $t): bool => $t->test($end));
        if ($stream->isEOF()) {
            throw new SyntaxError(sprintf('"%s" is not closed: {%% %s %%} is missing. A tag without content is written as {{ %s(…) }}.', $this->written, $end, $this->written), $token->getLine(), $stream->getSourceContext());
        }
        $stream->next();
        $stream->expect(Token::BLOCK_END_TYPE);

        return new TagNode($this->tag, $arguments, $body, $token->getLine());
    }

    public function getTag(): string
    {
        return $this->written;
    }
}
