<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The email an unlinked instance names as its owner, and the single-use link sent to it. The
 * address is kept only while the link can still be used; `email_hash` stays, for the sending
 * limits and so an address that said "this wasn't me" is not written to again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instance_claims', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            $table->uuid('instance_uuid')->index();
            $table->string('email')->nullable();
            $table->string('email_hash', 64)->index();
            $table->string('name')->nullable();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->uuid('confirmed_by_account_uuid')->nullable()->index();
            $table->timestamp('declined_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('created_ip', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instance_claims');
    }
};
