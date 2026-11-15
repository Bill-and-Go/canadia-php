<?php

declare(strict_types=1);

namespace BasilBook\Canadia\Exception;

/** The client has no way to send anything: no PSR-18 HTTP client was given and Guzzle is not installed (PHP only). */
final class CanadiaConfigException extends CanadiaException
{
}
