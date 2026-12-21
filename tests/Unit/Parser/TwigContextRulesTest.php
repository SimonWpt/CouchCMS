<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit\Parser;

use KContext;
use PHPUnit\Framework\TestCase;

/**
 * The two additions to KContext that Twig templates rely on: `set` that is valid until the end of the
 * request, and the mark on values that hold HTML.
 */
final class TwigContextRulesTest extends TestCase
{
    private KContext $ctx;

    public static function setUpBeforeClass(): void
    {
        if (!defined('K_COUCH_DIR')) {
            define('K_COUCH_DIR', dirname(__DIR__, 3) . '/couch/');
        }

        require_once K_COUCH_DIR . 'parser/parser.php';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->ctx = new KContext();
        $this->ctx->push('__ROOT__');
        $GLOBALS['CTX'] = $this->ctx;
    }

    public function testAValueSetInsideAScopeSurvivesTheScope(): void
    {
        $this->ctx->push('pages');
        $this->ctx->set_from_twig('last', 'inside');
        $this->ctx->pop();

        self::assertSame('inside', $this->ctx->get('last'));
    }

    public function testTheLegacyRuleLosesTheValueWhichIsWhatTheNewRuleIsFor(): void
    {
        $this->ctx->push('pages');
        $this->ctx->set('last', 'inside');
        $this->ctx->pop();

        self::assertNull($this->ctx->get('last'));
    }

    public function testANameTheEnclosingScopeProvidesIsReplacedThereAndInTheRoot(): void
    {
        $this->ctx->push('pages');
        $this->ctx->set('k_page_title', 'from the loop');

        $this->ctx->set_from_twig('k_page_title', 'mine');
        self::assertSame('mine', $this->ctx->get('k_page_title'), 'reading after writing returns what was written');

        // the next iteration provides its own value again
        $this->ctx->set('k_page_title', 'second page');
        self::assertSame('second page', $this->ctx->get('k_page_title'));
        $this->ctx->pop();

        self::assertSame('mine', $this->ctx->get('k_page_title'), 'what the author wrote remains afterwards');
    }

    public function testOnlyTheNearestProvidingScopeIsReplaced(): void
    {
        $this->ctx->push('pages');
        $this->ctx->set('x', 'outer');
        $this->ctx->push('repeat');
        $this->ctx->set('x', 'inner');

        $this->ctx->set_from_twig('x', 'new');
        self::assertSame('new', $this->ctx->get('x'));
        $this->ctx->pop();
        self::assertSame('outer', $this->ctx->get('x'));
        $this->ctx->pop();
        self::assertSame('new', $this->ctx->get('x'));
    }

    public function testTagsWithoutAScopeDoNotGetInTheWay(): void
    {
        $this->ctx->push('pages');
        $this->ctx->push('if'); // opens no scope
        $this->ctx->set_from_twig('seen', '1');
        $this->ctx->pop();
        $this->ctx->pop();

        self::assertSame('1', $this->ctx->get('seen'));
    }

    public function testAPartOfAnArrayIsWrittenWhereTheArrayLives(): void
    {
        $this->ctx->set('conf', ['a' => 1], 'global');
        $this->ctx->push('pages');
        $this->ctx->set('item', ['title' => 'old']);

        $this->ctx->set_from_twig('item.title', 'new');
        $this->ctx->set_from_twig('conf.b', 2);
        $this->ctx->set_from_twig('conf.list', []);
        $this->ctx->set_from_twig('conf.list.', 'first');
        $this->ctx->set_from_twig('conf.list.', 'second');

        self::assertSame('new', $this->ctx->get('item.title'));
        $this->ctx->pop();

        self::assertNull($this->ctx->get('item'));
        self::assertSame(['a' => 1, 'b' => 2, 'list' => ['first', 'second']], $this->ctx->get('conf'));
    }

    public function testNullAndBooleansAreStoredTheWayTheLegacySetStoresThem(): void
    {
        $this->ctx->set_from_twig('n', null);
        $this->ctx->set_from_twig('t', true);
        $this->ctx->set_from_twig('f', false);

        self::assertSame('', $this->ctx->get('n'));
        self::assertSame(1, $this->ctx->get('t'));
        self::assertSame(0, $this->ctx->get('f'));
    }

    public function testAMarkBelongsToTheValueItWasPutOn(): void
    {
        $this->ctx->set('text', '<p>rich</p>');
        self::assertFalse($this->ctx->is_markup('text'));

        $this->ctx->mark_markup('text');
        self::assertTrue($this->ctx->is_markup('text'));

        // any other value under the same name is not marked, whoever wrote it
        $this->ctx->set('text', '<script>alert(1)</script>');
        self::assertFalse($this->ctx->is_markup('text'));
    }

    public function testAMarkInAnInnerScopeDoesNotLeakToAnOuterVariableOfTheSameName(): void
    {
        $this->ctx->set('body', 'plain <b>text</b>');
        $this->ctx->push('repeat');
        $this->ctx->set('body', '<p>rich</p>');
        $this->ctx->mark_markup('body');
        self::assertTrue($this->ctx->is_markup('body'));
        $this->ctx->pop();

        self::assertFalse($this->ctx->is_markup('body'));
    }

    public function testAnOuterMarkDoesNotCoverAnInnerVariableOfTheSameName(): void
    {
        $this->ctx->set('body', '<p>rich</p>');
        $this->ctx->mark_markup('body');
        $this->ctx->push('pages');
        $this->ctx->set('body', '<p>rich</p>'); // equal text, but nobody marked it here

        self::assertFalse($this->ctx->is_markup('body'));
    }

    public function testSetFromTwigCarriesOrClearsTheMark(): void
    {
        $this->ctx->push('pages');
        $this->ctx->set('teaser', '<p>rich</p>');
        $this->ctx->mark_markup('teaser');

        $this->ctx->set_from_twig('teaser', '<i>typed by a visitor</i>');
        self::assertFalse($this->ctx->is_markup('teaser'));

        $this->ctx->set_from_twig('teaser', '<b>built by the template</b>', 1);
        self::assertTrue($this->ctx->is_markup('teaser'));
        $this->ctx->pop();
        self::assertTrue($this->ctx->is_markup('teaser'));

        $this->ctx->set_from_twig('teaser', 'plain');
        self::assertFalse($this->ctx->is_markup('teaser'));
    }

    public function testUnknownNamesAreNotMarkup(): void
    {
        $this->ctx->mark_markup('nothing');

        self::assertFalse($this->ctx->is_markup('nothing'));
        self::assertNull($this->ctx->get('nothing'));
    }
}
