<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;

/** PHP functions a site registers for its Twig templates with `$FUNCS->register_function()`. */
final class FunctionsTest extends TwigTestCase
{
    public function testARegisteredFunctionTakesPositionalAndNamedArguments(): void
    {
        $this->pair('fn/call', null, <<<'TPL'
            {{ shout('a<b') }} {{ shout('hi', 2) }} {{ shout('hey', mark='?', times=3) }} {{ shout(k_template_name) }}
            {% set loud = shout('<i>x</i>') %}[{{ loud }}] {{ badge('1 < 2') }} {% set b = badge('two') %}[{{ b }}]
            {{ pair('l', 'r').second }} {{ shout(shout('n'), 1)|lower }}
            TPL);

        self::assertSame(
            'A&lt;B! HI!! HEY??? EQ.PHP! [&lt;I&gt;X&lt;/I&gt;!] <span class="badge">1 &lt; 2</span> [<span class="badge">two</span>] r n!!',
            $this->twig('fn/call'),
        );
    }

    public function testANameThatIsTakenIsRefused(): void
    {
        $this->pair('fn/none', null, 'ok');

        self::assertSame('ok', $this->twig('fn/none', 'register=fresh_name'));
        self::assertStringContainsString('"pages" is the name of a tag', $this->twig('fn/none', 'register=pages'));
        self::assertStringContainsString('"cms_pages" is the name of a tag', $this->twig('fn/none', 'register=cms_pages'));
        self::assertStringContainsString('"embed" is the name of a tag', $this->twig('fn/none', 'register=embed'));
        self::assertStringContainsString('"max" is a function of Twig', $this->twig('fn/none', 'register=max'));
        self::assertStringContainsString('"shout" already registered', $this->twig('fn/none', 'register=shout'));
        self::assertStringContainsString('is not a valid function name', $this->twig('fn/none', 'register=' . rawurlencode('a-b')));
    }
}
