<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

use RuntimeException;

/** A legacy construct that cannot be written in Twig where it stands. The message says why. */
final class NoTwigForm extends RuntimeException {}
