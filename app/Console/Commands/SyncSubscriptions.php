<?php

namespace App\Console\Commands;

use App\Commerce\Stripe;
use App\Commerce\Subscriptions;
use App\Models\Subscription;
use Illuminate\Console\Command;

/**
 * `php artisan registry:subscriptions-sync` re-reads every subscription Stripe may still bill and
 * writes what Stripe says now, so a webhook that never arrived cannot leave a licence alive or
 * dead by mistake. Scheduled hourly (routes/console.php).
 */
class SyncSubscriptions extends Command
{
    protected $signature = 'registry:subscriptions-sync {--dry-run : List the subscriptions that would be read}';

    protected $description = 'Re-read live subscriptions from Stripe and correct their status and licences';

    public function handle(Subscriptions $subscriptions): int
    {
        if (! Stripe::configured()) {
            $this->error('Set STRIPE_SECRET first.');

            return self::FAILURE;
        }

        $changed = 0;
        $failed = 0;

        Subscription::query()->whereNotIn('status', Subscription::ENDED)->orderBy('id')->each(function (Subscription $subscription) use ($subscriptions, &$changed, &$failed) {
            if ($this->option('dry-run')) {
                $this->line("subscription  {$subscription->public_id}  {$subscription->status}");

                return;
            }

            $before = [$subscription->status, $subscription->cancel_at_period_end, $subscription->current_period_end?->getTimestamp()];

            try {
                $now = $subscriptions->sync($subscription->stripe_subscription_id) ?? $subscription;
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("subscription  {$subscription->public_id}  failed: {$e->getMessage()}");

                return;
            }

            if ($before !== [$now->status, $now->cancel_at_period_end, $now->current_period_end?->getTimestamp()]) {
                $changed++;
                $this->line("subscription  {$subscription->public_id}  {$before[0]} -> {$now->status}");
            }
        });

        if (! $this->option('dry-run')) {
            $this->info("Subscriptions corrected: {$changed}.".($failed ? " Failed: {$failed}." : ''));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
