<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit\Parser;

use KContext;
use KNode;
use KTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `cms:incr` and `cms:decr` on a variable that is not set yet (or holds text) ended in an error 500 on
 * PHP 8: '' + 1 throws a TypeError. Such a variable counts from 0, as it did on PHP 7.
 */
final class CounterTagsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!defined('K_COUCH_DIR')) {
            define('K_COUCH_DIR', dirname(__DIR__, 3) . '/couch/');
        }

        require_once K_COUCH_DIR . 'parser/parser.php';
        require_once K_COUCH_DIR . 'tags.php';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $ctx = new KContext();
        $ctx->push('__ROOT__');
        $GLOBALS['CTX'] = $ctx;
    }

    /**
     * Runs the tag the way the parser does: the first parameter is a variable, handed over by name
     * (attribute) and by its current value (resolved parameter).
     */
    private static function runTag(string $tag, string $variable, ?string $step = null): mixed
    {
        /** @var KContext $ctx */
        $ctx = $GLOBALS['CTX'];
        $current = $ctx->get($variable);

        $attributes = [['value_type' => K_VAL_TYPE_VARIABLE, 'value' => $variable]];
        $params = [['lhs' => '', 'op' => '', 'rhs' => is_array($current) ? $current : trim((string) $current)]];
        if ($step !== null) {
            $attributes[] = ['value_type' => K_VAL_TYPE_LITERAL, 'value' => $step];
            $params[] = ['lhs' => '', 'op' => '', 'rhs' => $step];
        }

        $tags = new KTags();
        $tags->{$tag}($params, new KNode(K_NODE_TYPE_CODE, $tag, $attributes));

        $value = $ctx->get($variable);

        // what a template shows: the value as text
        return is_array($value) ? $value : (string) $value;
    }

    /**
     * @return iterable<string, array{string, mixed, ?string, mixed}>
     */
    public static function cases(): iterable
    {
        yield 'incr, not set' => ['incr', null, null, '1'];
        yield 'decr, not set' => ['decr', null, null, '-1'];
        yield 'incr, empty text' => ['incr', '', null, '1'];
        yield 'incr, text' => ['incr', 'abc', null, '1'];
        yield 'decr, text' => ['decr', 'abc', '2', '-2'];
        yield 'incr, number' => ['incr', '5', null, '6'];
        yield 'incr, number with step' => ['incr', '5', '10', '15'];
        yield 'incr, decimal' => ['incr', '2.5', null, '3.5'];
        yield 'decr, number' => ['decr', '5', '2', '3'];
        yield 'incr, step is text' => ['incr', '5', 'x', '6'];
        yield 'incr, array is left alone' => ['incr', ['a'], null, ['a']];
    }

    #[DataProvider('cases')]
    public function testCountsFromZeroWhenTheVariableHoldsNoNumber(string $tag, mixed $before, ?string $step, mixed $expected): void
    {
        /** @var KContext $ctx */
        $ctx = $GLOBALS['CTX'];
        if ($before !== null) {
            $ctx->set('counter', $before);
        }

        self::assertSame($expected, self::runTag($tag, 'counter', $step));
    }

    public function testCountsUpAcrossCalls(): void
    {
        self::runTag('incr', 'counter');
        self::runTag('incr', 'counter');

        self::assertSame('3', self::runTag('incr', 'counter'));
    }
}
