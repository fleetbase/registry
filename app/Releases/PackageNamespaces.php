<?php

namespace App\Releases;

use App\Models\Extension;
use App\Models\ExtensionPackage;
use App\Models\Organization;
use Illuminate\Support\Collection;

/**
 * Which package names an organization may claim for a new listing (plan, security
 * requirements): `@fleetbase/*` and `fleetbase/*` only for staff organizations; a scope or
 * vendor already used by another organization's packages never; otherwise a new scope must
 * be the organization's slug, one it already publishes under, or one staff granted in
 * `organizations.meta.namespaces`. Unscoped npm names are allowed.
 *
 * A listing that changed owner keeps its names, but its packages only count towards who holds
 * a namespace when the new owner could claim that namespace itself. Otherwise the listing is a
 * guest in it (`extensions.meta.guest_packages`, the package kinds): the previous owner keeps
 * the namespace and the new owner gets no right to new names under it.
 */
class PackageNamespaces
{
    /**
     * @param  Extension|null  $moving  a listing changing owner: its own packages are left out,
     *                                  so the answer is whether the organization could hold the
     *                                  namespace without it
     * @return list<string> why the name cannot be claimed; empty when it can
     */
    public function errors(Organization $organization, string $kind, string $name, ?Extension $moving = null): array
    {
        $name = strtolower($name);
        $namespace = ExtensionPackage::namespaceOf($kind, $name);
        if ($namespace === null) {
            return [];
        }

        $display = $kind === ExtensionPackage::KIND_NPM ? '@'.$namespace : $namespace;

        if (ExtensionPackage::isReservedNamespace($namespace)) {
            return $organization->isStaff() ? [] : ["The '{$display}' package namespace is reserved for Fleetbase."];
        }

        $owners = $this->holders($kind, $display, $moving);

        if ($owners->contains(fn ($uuid) => $uuid !== $organization->uuid)) {
            return ["The '{$display}' namespace belongs to another publisher."];
        }

        $granted = array_map('strtolower', (array) data_get($organization->meta, 'namespaces', []));
        if ($namespace === strtolower($organization->slug) || $owners->isNotEmpty() || $organization->isStaff() || in_array($namespace, $granted, true)) {
            return [];
        }

        $expected = $kind === ExtensionPackage::KIND_NPM ? '@'.$organization->slug.'/…' : $organization->slug.'/…';

        return ["New package namespaces must match your organization slug ({$expected}); ask Fleetbase staff to grant '{$display}'."];
    }

    /**
     * Whether the organization publishes under the namespace: one of its listings, other than
     * `$except` and not a guest in it, has a package of this kind there.
     */
    public function publishesUnder(Organization $organization, string $kind, string $namespace, ?Extension $except = null): bool
    {
        $display = $kind === ExtensionPackage::KIND_NPM ? '@'.$namespace : $namespace;

        return $this->holders($kind, $display, $except)->contains($organization->uuid);
    }

    /**
     * Uuids of the organizations that hold the namespace (`@scope` or `vendor`) through a
     * package of this kind. Guest listings and `$except` do not count.
     *
     * @return Collection<int, string>
     */
    protected function holders(string $kind, string $display, ?Extension $except = null): Collection
    {
        $prefix = $display.'/';

        return ExtensionPackage::query()
            ->join('extensions', 'extensions.uuid', '=', 'extension_packages.extension_uuid')
            ->where('extension_packages.kind', $kind)
            ->whereRaw('substr(extension_packages.name, 1, ?) = ?', [strlen($prefix), $prefix])
            ->when($except !== null, fn ($q) => $q->where('extensions.uuid', '!=', $except->uuid))
            ->get(['extensions.organization_uuid as organization_uuid', 'extensions.meta as extension_meta'])
            ->reject(function ($row) use ($kind) {
                $meta = is_string($row->extension_meta) ? json_decode($row->extension_meta, true) : $row->extension_meta;

                return in_array($kind, (array) data_get($meta, 'guest_packages', []), true);
            })
            ->pluck('organization_uuid')
            ->unique()
            ->values();
    }
}
