<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use CouchCMS\Security\Captcha;
use PHPUnit\Framework\TestCase;

final class CaptchaTest extends TestCase
{
    public function testCodeHasTheRequestedLengthAndNoAmbiguousCharacters(): void
    {
        $captcha = new Captcha();
        $seen = [];

        for ($i = 0; $i < 200; ++$i) {
            $code = $captcha->generateCode(4);
            self::assertMatchesRegularExpression('/^[ACDEFGHJKMNPRTUVWXY34679]{4}$/', $code);
            $seen[$code] = true;
        }

        self::assertGreaterThan(190, count($seen), 'codes repeat far too often to be random');
        self::assertSame(6, strlen($captcha->generateCode(6)));
    }

    public function testImageIsAPngOfTheExpectedSize(): void
    {
        $png = (new Captcha())->render('AC3F');
        $size = getimagesizefromstring($png);

        self::assertIsArray($size);
        self::assertSame([175, 45, IMAGETYPE_PNG], [$size[0], $size[1], $size[2]]);
        self::assertNotSame($png, (new Captcha())->render('AC3F'), 'two images of the same code must differ');
    }

    public function testCodeIsAcceptedOnceWhateverItsCase(): void
    {
        $captcha = new Captcha();
        $session = [];
        $captcha->remember($session, 1, 'AC3F');

        self::assertSame(['k_captcha_code_1' => 'ac3f'], $session);
        self::assertTrue($captcha->check($session, 1, ' Ac3f '));
        self::assertSame([], $session);
        self::assertFalse($captcha->check($session, 1, 'AC3F'), 'a code must not be usable twice');
    }

    public function testWrongAnswerUsesTheCodeUp(): void
    {
        $captcha = new Captcha();
        $session = [];
        $captcha->remember($session, 1, 'AC3F');

        self::assertFalse($captcha->check($session, 1, 'XXXX'));
        self::assertFalse($captcha->check($session, 1, 'AC3F'), 'no second guess at the same image');
    }

    public function testMissingOrEmptyCodeNeverMatches(): void
    {
        $captcha = new Captcha();
        $session = ['k_captcha_code_2' => '', 'k_captcha_code_3' => ['x']];

        self::assertFalse($captcha->check($session, 1, ''));
        self::assertFalse($captcha->check($session, 2, ''));
        self::assertFalse($captcha->check($session, 3, 'x'));
    }

    public function testCaptchasOfOneSessionAreKeptApartAndLimited(): void
    {
        $captcha = new Captcha();
        $session = ['other' => 'kept'];

        for ($n = 1; $n <= 8; ++$n) {
            $captcha->remember($session, $n, 'CODE' . $n);
        }

        self::assertSame('kept', $session['other']);
        self::assertCount(Captcha::MAX_OPEN_CODES + 1, $session);
        self::assertFalse($captcha->check($session, 1, 'CODE1'), 'the oldest codes are dropped');
        self::assertFalse($captcha->check($session, 8, 'CODE7'), 'a code belongs to its own captcha');
        self::assertTrue($captcha->check($session, 7, 'CODE7'));

        // refreshing the image of a captcha replaces its code
        $captcha->remember($session, 5, 'NEW5');
        self::assertFalse($captcha->check($session, 5, 'CODE5'));
        $captcha->remember($session, 5, 'NEW5');
        self::assertTrue($captcha->check($session, 5, 'NEW5'));
    }
}
