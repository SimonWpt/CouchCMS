<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Support;

use RuntimeException;

/** The templates and pages the Twig tests work on. Installed once per test site. */
final class Fixtures
{
    private static bool $installed = false;

    public static function install(TestSite $site): void
    {
        if (self::$installed) {
            return;
        }
        self::$installed = true;

        // The addons that need a configuration get the one they ship as an example.
        foreach (['cart', 'extended'] as $addon) {
            $example = $site->dir . '/couch/addons/' . $addon . '/config.example.php';
            if (!is_file($example) || !copy($example, dirname($example) . '/config.php')) {
                throw new RuntimeException('No example configuration for the addon ' . $addon);
            }
        }

        // What a site would put into its kfunctions.php.
        $site->write('couch/addons/kfunctions.php', <<<'PHP'
            <?php
            if ( !defined('K_COUCH_DIR') ) die();

            // every addon that ships with the fork
            require_once( K_COUCH_DIR.'addons/cart/cart.php' );
            require_once( K_COUCH_DIR.'addons/inline/inline.php' );
            require_once( K_COUCH_DIR.'addons/extended/extended-folders.php' );
            require_once( K_COUCH_DIR.'addons/extended/extended-comments.php' );
            require_once( K_COUCH_DIR.'addons/extended/extended-users.php' );
            require_once( K_COUCH_DIR.'addons/routes/routes.php' );
            require_once( K_COUCH_DIR.'addons/jcropthumb/jcropthumb.php' );
            require_once( K_COUCH_DIR.'addons/page-builder/page-builder.php' );
            require_once( K_COUCH_DIR.'addons/sub-templates/sub-templates.php' );
            require_once( K_COUCH_DIR.'addons/bootstrap-grid/bootstrap-grid.php' );

            $FUNCS->register_function( 'shout', function( $text, $times = 1, $mark = '!' ){
                return strtoupper( (string)$text ) . str_repeat( (string)$mark, (int)$times );
            } );
            $FUNCS->register_function( 'badge', function( $text ){
                return '<span class="badge">' . htmlspecialchars( (string)$text, ENT_QUOTES, 'UTF-8' ) . '</span>';
            }, 1 );
            $FUNCS->register_function( 'pair', function( $a, $b ){ return array( 'first'=>$a, 'second'=>$b ); } );

            $FUNCS->register_function( 'boom', function( $text ){ throw new \RuntimeException( 'boom ' . $text ); } );

            // Mails are not sent: the last one is kept, and <cms:last_mail /> shows it.
            $FUNCS->add_event_listener( 'alter_send_mail', function( &$from, &$to, &$subject, &$text, &$headers, &$result ){
                $GLOBALS['test_last_mail'] = "From: $from\nTo: $to\nSubject: $subject\nContent-Type: " . ( $headers['Content-Type'] ?? '' ) . "\n\n" . $text;
                $result = true;
                return true;
            } );
            $FUNCS->register_tag( 'last_mail', function(){ return htmlspecialchars( $GLOBALS['test_last_mail'] ?? 'no mail', ENT_QUOTES, 'UTF-8' ); } );

            // registrations that have to be refused (FunctionsTest)
            if( isset($_GET['register']) ){
                $FUNCS->register_function( (string)$_GET['register'], 'strtoupper' );
            }
            PHP);

        // A clonable template with the field types that matter for escaping, defined the legacy way.
        $site->write('news.php', <<<'TPL'
            <?php require_once( 'couch/cms.php' ); ?>
            <cms:template title='News' clonable='1'>
                <cms:folder name='aktuelles' title='Aktuelles' />
                <cms:editable name='teaser' type='text' />
                <cms:editable name='text' type='richtext' />
                <cms:editable name='html' type='textarea' no_xss_check='1' />
                <cms:editable name='kind' type='dropdown' opt_values='Eins=1|Zwei=2' />
                <cms:repeatable name='images'>
                    <cms:editable name='title' type='text' />
                    <cms:editable name='body' type='richtext' />
                </cms:repeatable>
            </cms:template>
            <cms:if k_is_page>PAGE <cms:show k_page_title /></cms:if>
            <?php COUCH::invoke(); ?>
            TPL);

        // The names of all registered tags, for the coverage list.
        $site->write('tags.php', <<<'PHP'
            <?php
            require_once( 'couch/cms.php' );
            ob_end_clean();
            $names = array_keys( $FUNCS->tags );
            foreach( get_class_methods($TAGS) as $method ){
                if( $method[0]==='_' ) continue;
                $names[] = ( strpos($method, 'k_')===0 && in_array(substr($method, 2), KTwig::$prefixed_tags, true) ) ? substr( $method, 2 ) : $method;
            }
            sort( $names );
            header( 'Content-Type: application/json' );
            echo json_encode( array_values(array_unique($names)) );
            PHP);

        // Renders a snippet in the legacy notation (c=name) or its Twig twin (m=twig&c=name).
        $site->write('eq.php', <<<'TPL'
            <?php require_once( 'couch/cms.php' ); ?>
            <cms:template title='Eq' /><cms:set c="<cms:gpc 'c' method='get' />" /><cms:set m="<cms:gpc 'm' method='get' />" /><cms:if m=='twig'><cms:twig "<cms:show c />.twig" /><cms:else /><cms:embed "<cms:show c />.html" /></cms:if>
            <?php COUCH::invoke(); ?>
            TPL);

        $site->write('seed.php', <<<'TPL'
            <?php require_once( 'couch/cms.php' ); ?>
            <cms:template title='Seed' />
            <cms:set existing="<cms:pages masterpage='news.php' page_name='erste' show_future_entries='1' count_only='1' />" /><cms:if k_user_access_level ge '10'><cms:if existing=='0'>
            <cms:capture into='rows' is_json='1'>[{"title":"Bild <eins>","body":"<p>B1</p>"},{"title":"Zwei","body":"<p>B2</p>"}]</cms:capture>
            <cms:db_persist _masterpage='news.php' _mode='create' _invalidate_cache='0' k_page_title='Erste <b>News</b>' k_page_name='erste' k_publish_date='2026-01-01 10:00:00' teaser='Tom & Jerry <i>kursiv</i>' text='<p>Rich <strong>eins</strong></p>' html='<iframe src="about:blank"></iframe>' kind='2' images=rows><cms:if k_error>SEED-ERROR <cms:show k_error /></cms:if></cms:db_persist>
            <cms:db_persist _masterpage='news.php' _mode='create' _invalidate_cache='0' k_page_title='Zweite News' k_page_name='zweite' k_publish_date='2026-01-02 10:00:00' teaser='Kurz' text='<p>Rich zwei</p>' kind='1'><cms:if k_error>SEED-ERROR <cms:show k_error /></cms:if></cms:db_persist>
            <cms:db_persist _masterpage='news.php' _mode='create' _invalidate_cache='0' k_page_title='Dritte News' k_page_name='dritte' k_publish_date='2026-01-03 10:00:00' teaser='' text='<p>Rich drei</p>' kind='1'><cms:if k_error>SEED-ERROR <cms:show k_error /></cms:if></cms:db_persist>
            </cms:if></cms:if>
            SEEDED=<cms:pages masterpage='news.php' page_name='erste' count_only='1' /><cms:pages masterpage='news.php' page_name='dritte' count_only='1' />
            <?php COUCH::invoke(); ?>
            TPL);

        $site->visitAsAdmin('news.php');
        $site->visitAsAdmin('eq.php?c=none');
        $seeded = $site->get('seed.php', true);
        if (!str_contains($seeded->html(), 'SEEDED=11') || str_contains($seeded->body, 'SEED-ERROR')) {
            throw new RuntimeException('Seeding the test site failed: ' . substr($seeded->html(), 0, 600) . ' | ' . implode(' | ', $site->phpErrors()));
        }
    }
}
