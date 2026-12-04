<?php

namespace App\Services;

use App\Models\Instance;

/**
 * The caller of a catalog or package request as `ExtensionAccess` sees it: the organizations
 * behind its credential and, for an instance token, the instance.
 */
final class Viewer
{
    /** Memoised by `ExtensionAccess::privateExtensionUuids()`. */
    public ?array $privateUuids = null;

    /**
     * @param  list<string>  $organizationUuids
     */
    public function __construct(
        public readonly array $organizationUuids = [],
        public readonly ?Instance $instance = null,
    ) {}

    public static function anonymous(): self
    {
        return new self;
    }

    /**
     * An instance sees what its organization may see. The cloud platform instance acting for a
     * company sees what that company's organization may see, not what its own does: the
     * platform's organization owns private listings its companies have no part in.
     */
    public static function forInstance(Instance $instance): self
    {
        return new self([$instance->licensingOrganizationUuid()], $instance);
    }
}
