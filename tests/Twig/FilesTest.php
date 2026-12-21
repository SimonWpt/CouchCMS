<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Template\Twig\CouchExtension;
use CouchCMS\Tests\Support\TwigTestCase;

/**
 * Where Twig templates live and how a page uses one: `.twig` files below the snippets folder, a page file
 * that consists of one line, the regular page flow around it (template registration, page cache,
 * canonical URLs).
 */
final class FilesTest extends TwigTestCase
{
    private const string LEGACY_PAGE = <<<'TPL'
        <?php require_once( 'couch/cms.php' ); ?>
        <cms:template title='Files' clonable='1'><cms:editable name='intro' type='text' /></cms:template>
        <cms:if k_is_page>PAGE <cms:show k_page_name />: <cms:show intro /><cms:else />LIST <cms:pages stop_before='2026-02-01' orderby='page_name' order='asc'>[<cms:show k_page_name />]</cms:pages></cms:if>
        <?php COUCH::invoke(); ?>
        TPL;

    private const string TWIG_PAGE = <<<'TPL'
        {% template title='Files' clonable=1 %}{{ editable(name='intro', type='text') }}{% endtemplate %}
        {% if k_is_page %}PAGE {{ k_page_name }}: {{ intro }}{% else %}LIST {% pages stop_before='2026-02-01' orderby='page_name' order='asc' %}[{{ k_page_name }}]{% endpages %}{% endif %}
        TPL;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$site->write('files-legacy.php', self::LEGACY_PAGE);
        self::$site->write('files-twig.php', "<?php require_once( 'couch/cms.php' ); COUCH::render( 'files/page.twig' );\n");
        self::$site->write('couch/snippets/files/page.twig', self::TWIG_PAGE);
        self::$site->write('couch/snippets/files/seed.html', <<<'TPL'
            <cms:each 'files-legacy.php|files-twig.php' as='tpl'><cms:db_persist _masterpage=tpl _mode='create' _invalidate_cache='0' k_page_title='Alpha' k_page_name='alpha' k_publish_date='2026-01-01 10:00:00' intro='Intro A'><cms:if k_error>SEED-ERROR <cms:show k_error /></cms:if></cms:db_persist></cms:each>done
            TPL);
        self::$site->visitAsAdmin('files-legacy.php');
        self::$site->visitAsAdmin('files-twig.php');
        self::assertSame('done', self::clean(self::$site->get('eq.php?c=files/seed', true)));
        self::$site->phpErrors();
    }

    public function testAPageFileOfOneLineBehavesLikeItsLegacyTwin(): void
    {
        $pdo = self::$site->pdo();
        $fields = "SELECT f.name, f.k_type FROM couch_fields f JOIN couch_templates t ON t.id = f.template_id WHERE t.name = ? ORDER BY f.name";
        $rows = [];
        foreach (['files-legacy.php', 'files-twig.php'] as $template) {
            $statement = $pdo->prepare($fields);
            $statement->execute([$template]);
            $rows[$template] = $statement->fetchAll();
        }
        self::assertNotSame([], $rows['files-legacy.php']);
        self::assertSame($rows['files-legacy.php'], $rows['files-twig.php']);

        foreach (['', '?p=%d'] as $query) {
            $views = [];
            foreach (['files-legacy.php', 'files-twig.php'] as $template) {
                $id = (int) self::$site->value("SELECT p.id FROM couch_pages p JOIN couch_templates t ON t.id = p.template_id WHERE t.name = ? AND p.page_name = 'alpha'", [$template]);
                $views[] = str_replace($template === 'files-twig.php' ? 'files-twig' : 'files-legacy', 'files-x', self::clean(self::$site->get($template . sprintf($query, $id))));
            }
            self::assertNotSame('', $views[0]);
            self::assertSame($views[0], $views[1], $query);
        }
        self::assertStringContainsString('PAGE alpha: Intro A', $views[1]);
    }

    public function testThePageCacheServesATwigPageLikeAnyOther(): void
    {
        // the cache is for visitors without a session, and a page is only cached after the second in
        // which the cache was last invalidated (the set-up above did that)
        self::$site->newVisitor();
        usleep(1_100_000);

        $restore = self::$site->configure(['K_USE_CACHE' => 1]);
        try {
            $pages = [];
            foreach (['files-legacy.php', 'files-twig.php'] as $template) {
                $first = self::$site->get($template)->body;
                self::$site->newVisitor(); // without the cookies of the first visit
                $pages[$template] = [$first, self::$site->get($template)->body];
            }
        } finally {
            $restore();
        }

        foreach ($pages as $template => [$first, $second]) {
            self::assertStringContainsString('LIST [alpha]', $first, $template);
            self::assertStringNotContainsString('Cached page', $first, $template);
            self::assertStringContainsString('LIST [alpha]', $second, $template);
            self::assertStringContainsString('Cached page', $second, $template);
        }
    }

    public function testATwigPageIsRedirectedToItsCanonicalUrl(): void
    {
        $restore = self::$site->configure(['K_PRETTY_URLS' => 1]);
        try {
            $legacy = self::$site->getWithoutRedirect('files-legacy.php?pname=alpha');
            $twig = self::$site->getWithoutRedirect('files-twig.php?pname=alpha');
        } finally {
            $restore();
        }

        self::assertSame(301, $legacy->status);
        self::assertSame(301, $twig->status);
        self::assertSame(self::$site->url . 'files-legacy/alpha.html', $legacy->location);
        self::assertSame(self::$site->url . 'files-twig/alpha.html', $twig->location);
    }

    public function testOnlyTwigFilesInsideTheSnippetsFolderAreLoaded(): void
    {
        self::$site->write('outside.twig', 'OUTSIDE-SECRET');
        self::$site->write('couch/snippets/files/plain.html', 'PLAIN {{ 1 + 1 }}');
        self::$site->write('couch/snippets/files/ok.twig', 'INSIDE');
        @symlink(self::$site->dir . '/outside.twig', self::$site->dir . '/couch/snippets/files/link.twig');

        $attempts = [
            "{{ embed('../../outside.twig') }}",
            "{{ embed('files/../../../outside.twig') }}",
            "{{ embed('" . self::$site->dir . "/outside.twig') }}",
            "{% include '../../outside.twig' %}",
            "{% include '/etc/hostname' %}",
            "{{ source('../config.php') }}",
            "{{ source('../../outside.twig') }}",
            "{{ source('files/plain.html') }}",
            "{% include 'files/plain.html' %}",
            "{{ include('files/link.twig') }}",
            "{{ source('files/link.twig') }}",
            "{% extends '../../outside.twig' %}",
        ];
        foreach ($attempts as $i => $attempt) {
            $this->pair('files/attempt' . $i, null, 'BEFORE ' . $attempt . ' AFTER');

            $visitor = $this->twig('files/attempt' . $i);
            self::assertStringNotContainsString('OUTSIDE-SECRET', $visitor, $attempt);
            self::assertStringNotContainsString('PLAIN', $visitor, $attempt);
            self::assertStringNotContainsString('AFTER', $visitor, $attempt);

            $admin = $this->twig('files/attempt' . $i, '', true);
            self::assertStringNotContainsString('OUTSIDE-SECRET', $admin, $attempt);
            self::assertStringContainsString('ERROR: Twig:', $admin, $attempt);
        }
        self::$site->phpErrors(); // the refusals are logged, which is what the next test looks at

        // the same names are fine for what they are meant for
        $this->pair('files/fine', null, "{{ embed('files/ok.twig') }} {{ include('files/ok.twig') }} {{ source('files/ok.twig') }} {{ embed('files/plain.html') }}");
        self::assertSame('INSIDE INSIDE INSIDE PLAIN {{ 1 + 1 }}', $this->twig('files/fine'));

        // the entry points
        self::$site->write('files-out.php', "<?php require_once( 'couch/cms.php' ); COUCH::render( '../../outside.twig' );\n");
        self::assertStringNotContainsString('OUTSIDE-SECRET', self::$site->get('files-out.php')->body);
        self::$site->write('couch/snippets/files/handover.html', "<cms:twig '../../outside.twig' />");
        self::assertStringNotContainsString('OUTSIDE-SECRET', $this->legacy('files/handover'));
        self::$site->phpErrors();
    }

    public function testCompiledTemplatesGoToTheProtectedCacheFolder(): void
    {
        $this->pair('files/cached', null, 'cached {{ k_template_name }}');
        self::assertSame('cached eq.php', $this->twig('files/cached'));

        $compiled = glob(self::$site->dir . '/storage/cache/twig/*/*.php') ?: [];
        self::assertNotSame([], $compiled);
        self::assertSame([], glob(self::$site->dir . '/couch/snippets/files/*.php') ?: []);

        // storage/ is closed to the browser by the rules WebServerConfigTest checks
        self::assertFileExists(dirname(__DIR__, 2) . '/storage/.htaccess');
    }

    public function testAChangeOfHowTagsAreCompiledReachesCachedTemplates(): void
    {
        // Twig rebuilds a cached template that is older than its extension: the extension counts as changed
        // when any file of the compile-time side changed, not only its own class
        $newest = 0;
        foreach (glob(dirname(__DIR__, 2) . '/src/Template/Twig/*.php') ?: [] as $file) {
            $newest = max($newest, (int) filemtime($file));
        }
        self::assertGreaterThan(0, $newest);
        self::assertSame($newest, (new CouchExtension(static fn(string $name): bool => false, [], []))->getLastModified());
    }
}
