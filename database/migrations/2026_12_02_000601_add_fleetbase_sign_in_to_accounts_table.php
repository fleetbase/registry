<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sign in with Fleetbase: one registry account per Fleetbase user (`fleetbase_sub`, the `sub` of
 * the Fleetbase ID token, becomes unique). Accounts imported from Fleetbase users already carry
 * that user's public id in `meta.public_id`, which is the same value, so they are linked here
 * and reach their account on their first Fleetbase sign-in without a password.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropIndex(['fleetbase_sub']);
            $table->unique('fleetbase_sub');
        });

        DB::table('accounts')
            ->whereNull('fleetbase_sub')
            ->whereNotNull('meta')
            ->orderBy('id')
            ->chunkById(500, function ($accounts) {
                foreach ($accounts as $account) {
                    $meta = json_decode((string) $account->meta, true);
                    $sub = is_array($meta) && ($meta['source'] ?? null) === 'users' ? ($meta['public_id'] ?? null) : null;

                    if (! is_string($sub) || $sub === '' || DB::table('accounts')->where('fleetbase_sub', $sub)->exists()) {
                        continue;
                    }

                    DB::table('accounts')->where('id', $account->id)->update(['fleetbase_sub' => $sub]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropUnique(['fleetbase_sub']);
            $table->index('fleetbase_sub');
        });
    }
};
