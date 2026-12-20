<?php

declare(strict_types=1);

namespace CouchCMS\Security;

use GdImage;
use NoDiscard;
use RuntimeException;

/**
 * The image behind `<cms:input type='captcha' />`: a short code drawn with GD's built-in font,
 * every character scaled, rotated and shifted on its own, with lines and dots across.
 *
 * Replaces the bundled Securimage 1.0.3 of 2008. The code comes from `random_int()`; no font
 * file, word list or audio output is involved.
 */
final class Captcha
{
    /** Session key of the code expected for the captcha with the given number on the page. */
    public const SESSION_PREFIX = 'k_captcha_code_';

    /** Codes kept per session: the forms open at the same time in one browser. */
    public const MAX_OPEN_CODES = 5;

    /** No characters that are easily taken for one another (0/O, 1/I/L, 5/S, 8/B ...). */
    private const CHARSET = 'ACDEFGHJKMNPRTUVWXY34679';

    private const WIDTH = 175;

    private const HEIGHT = 45;

    #[NoDiscard]
    public function generateCode(int $length = 4): string
    {
        $code = '';
        for ($i = 0; $i < max(1, $length); ++$i) {
            $code .= self::CHARSET[random_int(0, strlen(self::CHARSET) - 1)];
        }

        return $code;
    }

    /**
     * Stores the code for a later check() and drops the oldest ones beyond MAX_OPEN_CODES.
     *
     * @param array<array-key, mixed> $session the session data, usually $_SESSION
     */
    public function remember(array &$session, int $captchaNumber, string $code): void
    {
        $key = self::SESSION_PREFIX . $captchaNumber;
        unset($session[$key]); // moves a refreshed captcha to the end: it is the newest again

        $open = array_values(array_filter(
            array_keys($session),
            static fn(int|string $k): bool => is_string($k) && str_starts_with($k, self::SESSION_PREFIX),
        ));
        foreach (array_slice($open, 0, max(0, count($open) - (self::MAX_OPEN_CODES - 1))) as $oldest) {
            unset($session[$oldest]);
        }

        $session[$key] = strtolower($code);
    }

    /**
     * A code is good for one attempt: it is forgotten whether the answer was right or wrong.
     *
     * @param array<array-key, mixed> $session the session data, usually $_SESSION
     */
    #[NoDiscard]
    public function check(array &$session, int $captchaNumber, string $answer): bool
    {
        $key = self::SESSION_PREFIX . $captchaNumber;
        $expected = $session[$key] ?? null;
        unset($session[$key]);

        return is_string($expected) && $expected !== '' && hash_equals($expected, strtolower(trim($answer)));
    }

    /**
     * @return string the image as PNG data
     */
    #[NoDiscard]
    public function render(string $code): string
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        if ($image === false) {
            throw new RuntimeException('The captcha image could not be created.');
        }

        imagefill($image, 0, 0, $this->colour($image, 240, 255));

        for ($i = 0; $i < 60; ++$i) {
            imagesetpixel($image, random_int(0, self::WIDTH - 1), random_int(0, self::HEIGHT - 1), $this->colour($image, 120, 200));
        }
        for ($i = 0; $i < 4; ++$i) {
            imageline($image, random_int(0, self::WIDTH - 1), 0, random_int(0, self::WIDTH - 1), self::HEIGHT - 1, $this->colour($image, 170, 220));
        }

        $length = max(1, strlen($code));
        $cell = (int) floor((self::WIDTH - 20) / $length);
        for ($i = 0; $i < strlen($code); ++$i) {
            $glyph = $this->glyph($code[$i]);
            $x = 10 + $i * $cell + random_int(0, max(0, $cell - imagesx($glyph)));
            $y = random_int(0, max(0, self::HEIGHT - imagesy($glyph)));
            imagecopy($image, $glyph, $x, $y, 0, 0, imagesx($glyph), imagesy($glyph));
        }

        for ($i = 0; $i < 3; ++$i) {
            imagearc(
                $image,
                random_int(0, self::WIDTH),
                random_int(0, self::HEIGHT),
                random_int(self::WIDTH, self::WIDTH * 2),
                random_int(self::HEIGHT, self::HEIGHT * 2),
                random_int(0, 180),
                random_int(180, 360),
                $this->colour($image, 60, 140),
            );
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** One character: enlarged from the built-in font, rotated, on a transparent ground. */
    private function glyph(string $char): GdImage
    {
        $font = 5;
        $w = imagefontwidth($font);
        $h = imagefontheight($font);

        $small = imagecreatetruecolor(max(1, $w), max(1, $h));
        $scale = random_int(20, 26) / 10;
        $big = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        if ($small === false || $big === false) {
            throw new RuntimeException('The captcha image could not be created.');
        }

        foreach ([$small, $big] as $canvas) {
            imagealphablending($canvas, false);
            imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 255, 255, 255, 127));
        }
        imagealphablending($small, true);
        imagestring($small, $font, 0, 0, $char, $this->colour($small, 20, 110));
        imagecopyresampled($big, $small, 0, 0, 0, 0, imagesx($big), imagesy($big), $w, $h);

        $rotated = imagerotate($big, random_int(-18, 18), (int) imagecolorallocatealpha($big, 255, 255, 255, 127));
        if ($rotated === false) {
            return $big;
        }
        imagealphablending($rotated, true);

        return $rotated;
    }

    private function colour(GdImage $image, int $from, int $to): int
    {
        $channel = static fn(): int => max(0, min(255, random_int($from, $to)));

        return (int) imagecolorallocate($image, $channel(), $channel(), $channel());
    }
}
