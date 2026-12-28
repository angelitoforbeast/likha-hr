<?php

namespace App\Services;

/**
 * A fix on the Missing Status screen that cannot be saved. The message is written for the
 * person who tried, and is shown to them as it is. $settled: there is nothing left to fix,
 * someone else was first.
 */
class MissingStatusRefused extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $settled = false)
    {
        parent::__construct($message);
    }
}