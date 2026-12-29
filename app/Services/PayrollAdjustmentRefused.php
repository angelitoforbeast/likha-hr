<?php

namespace App\Services;

/** Adjustment lines that were not saved, with nothing changed. The message is for the user. */
class PayrollAdjustmentRefused extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
