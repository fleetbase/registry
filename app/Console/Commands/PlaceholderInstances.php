<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\Install;
use App\Models\Instance;
use App\Models\LicenceActivation;
use App\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The instances that CI runs and developers' machines registered by themselves, and nothing
 * else: self-hosted, registered without a code and never claimed (no confirmed owner), on a
 * placeholder host (`Instance::placeholderHost`: localhost, a loopback address, `.test`,
 * `.local`, …), with no extension installed and no licence seat, not seen for `--days` days.
 *
 * It lists them and changes nothing unless `--remove` is given. Removing soft-deletes each
 * instance (its token stops working) and its organization when that was created for it, nobody
 * joined it and no other instance is in it; `instance.removed` is recorded. A removed
 * instance is not revoked: if it was a developer's machine after all, its bridge registers
 * again as a new instance the next time an admin opens Extensions, where a revoked one would be
 * refused for good. Removed rows stay in the database (soft-deleted) and in the admin console.
 */
class PlaceholderInstances extends Command
{
    protected $signature = 'registry:placeholder-instances
                            {--days=7 : Only instances not seen for this many days}
                            {--remove : Soft-delete them (without it, only list them)}
                            {--limit=0 : Remove at most this many (0: all)}
                            {--json : Print the instances as JSON}';

    protected $description = 'List (or remove with --remove) self-registered, unclaimed instances on placeholder hosts: CI runs and local installs';

    public function handle(): int
    {
        $days = max(0, (int) $this->option('days'));
        $found = $this->candidates($days);
        $limit = max(0, (int) $this->option('limit'));
        if ($limit > 0) {
            $found = $found->take($limit);
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($found->map(fn (Instance $instance) => $this->row($instance))->values()->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['Instance', 'Host', 'Organization', 'Registered', 'Last seen'], $found->map(fn (Instance $instance) => array_values($this->row($instance)))->all());
            $this->line(sprintf('%d instance(s) on a placeholder host, unclaimed, with nothing installed, not seen for %d day(s).', $found->count(), $days));
            foreach ($found->countBy(fn (Instance $instance) => $instance->hostname() ?? '(none)')->sortDesc() as $host => $count) {
                $this->line(sprintf('  %4d  %s', $count, $host));
            }
        }

        if (! $this->option('remove')) {
            if (! $this->option('json')) {
                $this->info('Nothing was changed. Run again with --remove to soft-delete these instances.');
            }

            return self::SUCCESS;
        }

        $organizations = 0;
        foreach ($found as $instance) {
            DB::transaction(function () use ($instance, &$organizations) {
                $instance->delete();
                Event::record('instance.removed', $instance, null, ['reason' => 'placeholder_host', 'host' => $instance->hostname()]);

                $organization = $instance->organization;
                if ($organization && $organization->isUnclaimed() && ! $organization->instances()->exists()) {
                    $organization->delete();
                    $organizations++;
                }
            });
        }

        $this->info(sprintf('Removed %d instance(s) and %d organization(s) created for them.', $found->count(), $organizations));

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Instance>
     */
    protected function candidates(int $days): Collection
    {
        return Instance::query()
            ->with('organization')
            ->where('kind', Instance::KIND_SELF_HOSTED)
            ->whereNull('linked_at')
            ->whereNull('registered_by_account_uuid')
            ->whereNotNull('instance_key_hash')
            ->where(fn (Builder $q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subDays($days)))
            ->whereDoesntHave('installs', fn (Builder $q) => $q->whereIn('status', [Install::STATUS_INSTALLING, Install::STATUS_INSTALLED]))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from((new LicenceActivation)->getTable())->whereColumn('licence_activations.instance_uuid', 'instances.uuid')->whereNull('deactivated_at'))
            ->orderBy('created_at')
            ->get()
            ->filter(fn (Instance $instance) => ! $instance->isPlatform() && $instance->hasPlaceholderHost())
            ->values();
    }

    /**
     * @return array{id: string, host: string|null, organization: string|null, registered: string|null, last_seen: string|null}
     */
    protected function row(Instance $instance): array
    {
        return [
            'id' => $instance->public_id,
            'host' => $instance->host,
            'organization' => $instance->organization instanceof Organization ? $instance->organization->slug : null,
            'registered' => $instance->created_at?->toDateTimeString(),
            'last_seen' => $instance->last_seen_at?->toDateTimeString() ?? 'never',
        ];
    }
}
