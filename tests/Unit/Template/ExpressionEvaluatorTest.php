<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit\Template;

use CouchCMS\Template\ExpressionEvaluator;
use InvalidArgumentException;
use KParser;
use PHPUnit\Framework\TestCase;

final class ExpressionEvaluatorTest extends TestCase
{
    public function testEvaluatesArithmeticComparisonsAndLogicWithoutEval(): void
    {
        $evaluator = new ExpressionEvaluator();

        $ctx = [
            'count' => 5,
            'limit' => 10,
            'page' => ['title' => 'News', 'published' => true],
        ];

        self::assertSame(25, $evaluator->evaluate('count * 5', $ctx));
        self::assertTrue($evaluator->evaluate('count < limit && page.published == true', $ctx));
        self::assertFalse($evaluator->evaluate('count >= limit || page.title == "Other"', $ctx));
        self::assertTrue($evaluator->evaluate('!(count == 0) && (count + 5) == 10', $ctx));
    }

    public function testEvaluatesLegacyKParserConditionAttributes(): void
    {
        if (!defined('K_COUCH_DIR')) {
            define('K_COUCH_DIR', dirname(__DIR__, 3) . '/couch/');
        }
        require_once K_COUCH_DIR . 'parser/parser.php';

        $src = '<cms:if (score ge "10" && role == "admin") || override == "1">ok</cms:if>';
        $parser = new KParser($src);
        $dom = $parser->get_DOM();
        $ifNode = $dom->children[1];

        $evaluator = new ExpressionEvaluator();
        $ctx = ['score' => 12, 'role' => 'admin', 'override' => '0'];

        $result = $evaluator->evaluateConditionAttributes(
            $ifNode->attributes,
            static fn(string $name): mixed => $ctx[$name] ?? null,
        );
        self::assertTrue($result);

        $ctxFail = ['score' => 4, 'role' => 'user', 'override' => '0'];
        $resultFail = $evaluator->evaluateConditionAttributes(
            $ifNode->attributes,
            static fn(string $name): mixed => $ctxFail[$name] ?? null,
        );
        self::assertFalse($resultFail);
    }

    public function testRejectsFunctionCallsAndCodeInjectionAttempts(): void
    {
        $evaluator = new ExpressionEvaluator();

        $this->expectException(InvalidArgumentException::class);
        $_ = $evaluator->evaluate('system("id") == 0');
    }

    public function testRejectsDivisionByZero(): void
    {
        $evaluator = new ExpressionEvaluator();

        $this->expectException(InvalidArgumentException::class);
        $_ = $evaluator->evaluate('10 / 0');
    }
}
