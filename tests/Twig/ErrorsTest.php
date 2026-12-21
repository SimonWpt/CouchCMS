<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A mistake in a Twig file: the super-admin, who is working on the template, gets the message with file
 * and line. Everybody else gets the generic error page, and the message goes to the log.
 */
final class ErrorsTest extends TwigTestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function mistakes(): iterable
    {
        yield 'syntax error' => ["line one\n{% if k_template_name %}never closed", 'Unexpected end of template', 'errors/case.twig:2'];
        yield 'unknown tag' => ["a\nb\n{% no_such_tag 'x' %}{% endno_such_tag %}", 'Unknown "no_such_tag" tag', 'errors/case.twig:3'];
        yield 'unknown function' => ["{{ no_such_function(1) }}", 'Unknown "no_such_function" function', 'errors/case.twig:1'];
        yield 'unknown filter' => ["\n{{ k_template_name|no_such_filter }}", 'Unknown "no_such_filter" filter', 'errors/case.twig:2'];
        yield 'missing end of a Couch tag' => ["{% pages masterpage='news.php' %}x", '"pages" is not closed', 'errors/case.twig:1'];
        yield 'missing file' => ["\n\n{{ embed('errors/not-there.twig') }}", 'Unable to find template "errors/not-there.twig"', 'errors/case.twig:3'];
        yield 'error while running' => ["\n{{ boom('x') }}", 'An exception has been thrown during the rendering of a template', 'errors/case.twig:2'];
    }

    #[DataProvider('mistakes')]
    public function testTheSuperAdminSeesWhatIsWrongAndWhere(string $template, string $message, string $where): void
    {
        $this->pair('errors/case', null, $template);

        $admin = self::$site->get('eq.php?m=twig&c=errors/case', true);
        self::assertStringContainsString('ERROR: Twig: ', $admin->body);
        self::assertStringContainsString(htmlspecialchars($message, ENT_QUOTES), $admin->body);
        self::assertStringContainsString('(' . $where . ')', $admin->body);

        self::$site->phpErrors();
    }

    #[DataProvider('mistakes')]
    public function testAVisitorSeesTheGenericErrorPageAndTheMessageIsLogged(string $template, string $message, string $where): void
    {
        $this->pair('errors/case', null, '{# SECRET-SOURCE-MARKER #}' . $template);

        $visitor = self::$site->get('eq.php?m=twig&c=errors/case');
        self::assertSame(500, $visitor->status);
        self::assertSame('<h1>Internal error</h1><p>The request could not be completed.</p>', trim($visitor->body));
        self::assertStringNotContainsString('SECRET-SOURCE-MARKER', $visitor->body);

        $log = implode("\n", self::$site->phpErrors());
        self::assertStringContainsString($message, $log);
        self::assertStringContainsString('case.twig', $log);
    }

    public function testAnErrorInAnEmbeddedFileNamesThatFile(): void
    {
        self::$site->write('couch/snippets/errors/inner.twig', "ok\n{{ broken( }}");
        $this->pair('errors/outer', null, "{{ embed('errors/inner.twig') }}");

        $admin = self::$site->get('eq.php?m=twig&c=errors/outer', true);
        self::assertStringContainsString('ERROR: Twig:', $admin->body);
        self::assertStringContainsString('errors/inner.twig:2', $admin->body);

        self::$site->phpErrors();
    }
}
