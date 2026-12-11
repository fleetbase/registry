<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An instance can now register itself without a code (`POST /v1/instances/register/auto`). Such
 * an instance is unlinked until someone confirms they own it: `linked_at` is null. Every instance
 * that exists today was registered with a code or by the cloud platform, so it is linked.
 * `instance_key_hash` is the SHA-256 of the id an instance generates for itself, which finds the
 * same instance again when it registers without its token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instances', function (Blueprint $table) {
            $table->timestamp('linked_at')->nullable()->index()->after('status');
            $table->string('instance_key_hash', 64)->nullable()->index()->after('token_hash');
        });

        DB::table('instances')->whereNull('linked_at')->update(['linked_at' => DB::raw('coalesce(created_at, updated_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::table('instances', function (Blueprint $table) {
            $table->dropIndex(['linked_at']);
            $table->dropIndex(['instance_key_hash']);
            $table->dropColumn(['linked_at', 'instance_key_hash']);
        });
    }
};
