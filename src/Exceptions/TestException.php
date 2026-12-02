<?php

namespace NoPanic\Client\Exceptions;

use RuntimeException;

/**
 * Thrown on purpose to check that reports arrive. It is the only class of this package that is reported.
 */
final class TestException extends RuntimeException {}
