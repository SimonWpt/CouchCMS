<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TestSite;
use PHPUnit\Framework\TestCase;

/** The harness itself: a template written into the test site is rendered by the legacy engine. */
final class TestSiteTest extends TestCase
{
    public function testRendersALegacyTemplateAndReportsNoPhpErrors(): void
    {
        $site = TestSite::shared();
        $site->write('harness.php', <<<'TPL'
            <?php require_once( 'couch/cms.php' ); ?>
            <cms:template title='Harness' />
            SITE=<cms:show k_site_link /> ADMIN=<cms:if k_user_access_level ge '10'>yes<cms:else />no</cms:if>
            <?php COUCH::invoke(); ?>
            TPL);

        $asAdmin = $site->visitAsAdmin('harness.php');
        self::assertSame(200, $asAdmin->status, $asAdmin->body);
        self::assertStringContainsString('SITE=' . $site->url . ' ADMIN=yes', $asAdmin->html());

        $asVisitor = $site->get('harness.php');
        self::assertStringContainsString('SITE=' . $site->url . ' ADMIN=no', $asVisitor->html());

        self::assertSame(1, (int) $site->value("SELECT COUNT(*) FROM couch_templates WHERE name = 'harness.php'"));
        self::assertSame([], $site->phpErrors());
    }
}
