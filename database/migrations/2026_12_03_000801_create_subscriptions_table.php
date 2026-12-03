<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscriptions: the registry's copy of each Stripe subscription, one Stripe customer per buyer
 * organization, a purchase row per paid invoice, and the licence and checkout tied to their
 * subscription.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            $table->string('public_id', 191)->unique();
            $table->uuid('extension_uuid')->index();
            $table->uuid('organization_uuid')->index();
            $table->uuid('account_uuid')->nullable()->index();
            $table->uuid('instance_uuid')->nullable()->index();
            $table->uuid('licence_uuid')->nullable()->index();
            $table->string('stripe_subscription_id')->unique();
            $table->string('stripe_customer_id')->nullable()->index();
            $table->string('status', 32)->index();
            $table->string('interval', 8)->nullable();
            $table->bigInteger('amount')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->json('price_snapshot')->nullable();
            $table->unsignedInteger('fee_rate_bps')->default(0);
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable()->index();
            $table->timestamp('updated_at')->nullable();

            $table->index(['extension_uuid', 'organization_uuid']);
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->string('stripe_customer_id')->nullable()->index();
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->uuid('subscription_uuid')->nullable()->index();
            $table->string('stripe_invoice_id')->nullable()->unique();
        });

        Schema::table('licences', function (Blueprint $table) {
            $table->uuid('subscription_uuid')->nullable()->index();
        });

        Schema::table('checkouts', function (Blueprint $table) {
            $table->string('mode', 16)->default('payment');
            $table->uuid('subscription_uuid')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('checkouts', function (Blueprint $table) {
            $table->dropIndex(['subscription_uuid']);
            $table->dropColumn(['mode', 'subscription_uuid']);
        });

        Schema::table('licences', function (Blueprint $table) {
            $table->dropIndex(['subscription_uuid']);
            $table->dropColumn('subscription_uuid');
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->dropIndex(['subscription_uuid']);
            $table->dropUnique(['stripe_invoice_id']);
            $table->dropColumn(['subscription_uuid', 'stripe_invoice_id']);
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropIndex(['stripe_customer_id']);
            $table->dropColumn('stripe_customer_id');
        });

        Schema::dropIfExists('subscriptions');
    }
};
