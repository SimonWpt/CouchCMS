<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Error\SyntaxError;
use Twig\Node\Node;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;

/** Replaces Twig's own `set`, so that the value lands in Couch's context (see SetNode). */
final class SetTokenParser extends AbstractTokenParser
{
    public function parse(Token $token): Node
    {
        $stream = $this->parser->getStream();
        $name = $stream->expect(Token::NAME_TYPE)->getValue();
        if (!is_string($name)) {
            throw new SyntaxError('"set" needs the name of a variable.', $token->getLine(), $stream->getSourceContext());
        }
        if ($stream->test(Token::PUNCTUATION_TYPE, ',')) {
            throw new SyntaxError('"set" takes one variable at a time here.', $token->getLine(), $stream->getSourceContext());
        }

        if ($stream->nextIf(Token::OPERATOR_TYPE, '=') !== null) {
            $value = $this->parser->parseExpression();
            $stream->expect(Token::BLOCK_END_TYPE);

            return new SetNode($name, $value, null, $token->getLine());
        }

        $stream->expect(Token::BLOCK_END_TYPE);
        $body = $this->parser->subparse(static fn(Token $t): bool => $t->test('endset'), true);
        $stream->expect(Token::BLOCK_END_TYPE);

        return new SetNode($name, null, $body, $token->getLine());
    }

    public function getTag(): string
    {
        return 'set';
    }
}
