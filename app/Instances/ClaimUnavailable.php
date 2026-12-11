<?php

namespace App\Instances;

use RuntimeException;

/**
 * The confirmation link cannot be used: it was used already, expired, was replaced by a newer
 * one, or its instance is revoked, removed or already has an owner.
 */
class ClaimUnavailable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This link was already used or has expired. Send a new one from your Fleetbase console: Admin → Registry Config.');
    }
}
