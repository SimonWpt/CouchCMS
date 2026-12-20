<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use PHPUnit\Framework\TestCase;

/**
 * Guards for defects found by running the optional addons (extended users, comments and folders,
 * routes, repeatable regions, secure files, cart and PayPal) and a concurrent write load against
 * a test installation. The code lives in the legacy `couch/` tree, which is not loadable in a
 * unit test, so the guards pin the lines that carry each fix.
 */
final class AddonRegressionTest extends TestCase
{
    private static function couch(string $file): string
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/couch/' . $file);
        self::assertIsString($source);

        return $source;
    }

    /**
     * The core hands the error message of the `comment_inserted` event over by reference (since 2016);
     * the addon only returned it, so a comment with invalid custom fields was stored without them.
     */
    public function testCommentWithInvalidCustomFieldsIsRejected(): void
    {
        $addon = self::couch('addons/extended/extended-comments.php');

        self::assertStringContainsString('function insert_custom_comment_fields( $comment_id, $arr_insert, &$approved, $params, $node, &$err_msg=\'\' )', $addon);
        self::assertStringContainsString("\$err_msg = strlen( \$str_err ) ? \$str_err : 'Invalid input';", $addon);
        self::assertStringContainsString("'comment_inserted', array(\$comment_id, \$arr_insert, &\$approved, \$params, \$node, &\$err_msg)", self::couch('functions.php'));
    }

    /** A visitor sets the custom fields the comment form shows, and nothing else; the input is untrusted. */
    public function testCommentFormAcceptsOnlyItsOwnFieldsAsUntrustedInput(): void
    {
        $addon = self::couch('addons/extended/extended-comments.php');

        self::assertStringContainsString('isset($_POST[$f->name]) && array_key_exists($f->name, $form_fields)', $addon);
        self::assertMatchesRegularExpression('/array_key_exists\(\$f->name, \$form_fields\) \)\{\s+\$f->trust_mode = 0;\s+\$f->store_posted_changes/', $addon);
    }

    /** `name[]=..` and `name[a][b]=..` where one value is expected must not raise warnings or errors. */
    public function testArraysInPlaceOfSingleValuesAreIgnored(): void
    {
        self::assertStringContainsString("if( !is_null(\$post_val) && !is_scalar(\$post_val) ) \$post_val = '';", self::couch('field.php'));
        self::assertStringContainsString("if( !is_scalar(\$val) ) \$val = '';", self::couch('functions.php'));
        self::assertStringContainsString("!is_string(\$_GET['auth'])", self::couch('download.php'));
        self::assertStringContainsString("is_string(\$_GET['q'])", self::couch('addons/routes/routes.php'));
        self::assertStringContainsString('if( is_scalar($value) ) $ipn[(string)$key] = (string)$value;', self::couch('tags.php'));

        $users = self::couch('addons/extended/extended-users.php');
        self::assertSame(2, substr_count($users, "is_string(\$_GET['redirect'])"));
        self::assertSame(2, substr_count($users, "is_string(\$_GET['key'])"));
    }

    /** Activation and password reset compare their signed links the same, timing-safe way. */
    public function testSignedLinksOfTheUsersAddonAreComparedInConstantTime(): void
    {
        $users = self::couch('addons/extended/extended-users.php');

        self::assertSame(2, substr_count($users, 'if( !hash_equals($AUTH->get_hash($'));
        self::assertStringNotContainsString('$data !== $AUTH->get_hash(', $users);
    }

    /** The password fields of a user page are saved as the type they are registered with. */
    public function testDummyPasswordFieldRestoresItsType(): void
    {
        self::assertMatchesRegularExpression(
            '/\$type = \$this->k_type;\s+\$this->k_type = \'password\';\s+\$html = KField::_render\([^;]+;[^\n]*\s+\$this->k_type = \$type;/',
            self::couch('addons/extended/extended-users.php'),
        );
    }

    /** PayPal's notification is sent back unchanged (no stripslashes), and only as plain name=value pairs. */
    public function testPaypalNotificationIsEchoedUnchanged(): void
    {
        $tags = self::couch('tags.php');

        self::assertStringContainsString("\$req .= '&' . urlencode( \$key ) . '=' . urlencode( \$value );", $tags);
        self::assertStringNotContainsString('urlencode( stripslashes($value) )', $tags);
    }

    /** An empty cart is not sent to PayPal. */
    public function testCheckoutOfAnEmptyCartDoesNotRedirect(): void
    {
        self::assertStringContainsString('if( is_array($items) && count($items) ){', self::couch('addons/cart/cart.php'));
    }

    /**
     * Concurrent use: the session list of an account is read and written under the write lock, a list
     * skips a page that was deleted while it was being built, and a list view survives the moment in
     * which its template has no default page.
     */
    public function testConcurrentLoginsDeletesAndListViews(): void
    {
        $auth = self::couch('auth/auth.php');
        self::assertMatchesRegularExpression('/function _store_session_token\(.*?\$DB->begin\(\);\s+\$raw = \$FUNCS->get_setting\(.*?set_setting\([^\n]+\n\s+\$DB->commit\(\);/s', $auth);
        self::assertMatchesRegularExpression('/function _revoke_session_token\(.*?\$DB->begin\(\);.*?\$DB->commit\(\);\s+\}/s', $auth);

        $tags = self::couch('tags.php');
        self::assertStringContainsString('array_splice( $rs, $x, 1 );', $tags);
        self::assertStringContainsString("if( \$pg->err_msg=='Page not found' ) continue;", $tags);

        self::assertStringContainsString("\$rs[0]['is_master'] = '1';", self::couch('page.php'));
    }

    /** Regular saves of these addons ran into undefined variables on PHP 8. */
    public function testAddonsInitialiseTheirVariables(): void
    {
        self::assertStringContainsString('$set_explictly = 0;', self::couch('addons/repeatable/repeatable.php'));
        self::assertStringContainsString("if( !isset(\$data[\$row][\$c->name]) ) \$data[\$row][\$c->name] = '';", self::couch('addons/repeatable/repeatable.php'));
        self::assertStringContainsString('$process_image = 0;', self::couch('addons/data-bound-form/securefile.php'));
        self::assertStringContainsString('var $_assoc_page = null;', self::couch('folder.php'));
        self::assertStringNotContainsString('new KError()/*dummy*/', self::couch('folder.php'));
        self::assertStringNotContainsString('new KError()/*dummy*/', self::couch('edit-folders.php'));
        self::assertStringNotContainsString('new KError()/*dummy*/', self::couch('theme/_system/register.php'));
    }
}
