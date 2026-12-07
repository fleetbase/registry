<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transfers of a listing from one organization to another.
 *
 * A row is an offer: the current owner (or staff) offers the listing to another organization,
 * whose owners and admins accept or decline it. `accepted` rows are the listing's ownership
 * history. Staff can also transfer directly; that row is created already `accepted` with
 * `immediate` set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('extension_transfers', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            $table->string('public_id', 191)->unique();
            $table->uuid('extension_uuid')->index();
            $table->uuid('from_organization_uuid')->index();
            $table->uuid('to_organization_uuid')->index();
            $table->uuid('offered_by_account_uuid')->nullable();
            $table->uuid('decided_by_account_uuid')->nullable();
            $table->string('status', 16)->default('pending')->index();
            // Offered or made by registry staff rather than the owning organization.
            $table->boolean('by_staff')->default(false);
            // A staff transfer made without the receiving organization's acceptance.
            $table->boolean('immediate')->default(false);
            // The previous owner receives an access grant when the transfer completes.
            $table->boolean('keep_access')->default(false);
            $table->string('note', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('extension_transfers');
    }
};
