<?php

namespace App\Releases;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A release action that its current status does not allow. Renders as 409.
 */
class InvalidReleaseTransition extends ConflictHttpException
{
    /** How each status reads after "A release that …". */
    protected const STATES = [
        'uploaded' => 'is uploaded',
        'checking' => 'is being checked',
        'failed_checks' => 'failed its checks',
        'submitted' => 'is submitted',
        'in_review' => 'is in review',
        'approved' => 'is approved',
        'rejected' => 'was rejected',
        'published' => 'is published',
        'yanked' => 'was yanked',
    ];

    public static function make(string $action, string $from): static
    {
        $state = self::STATES[$from] ?? 'is '.str_replace('_', ' ', $from);

        return new static("A release that {$state} cannot be {$action}.");
    }
}
