<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The personal token that created a personal token, when one did (`POST /v1/account/tokens`
 * called with a token rather than the website session). Revoking a token revokes the tokens
 * it created.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tokens', function (Blueprint $table) {
            $table->uuid('parent_uuid')->nullable()->after('organization_uuid')->index();
        });
    }

    public function down(): void
    {
        Schema::table('tokens', function (Blueprint $table) {
            $table->dropIndex(['parent_uuid']);
            $table->dropColumn('parent_uuid');
        });
    }
};
