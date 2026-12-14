<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription pricing: a listing sold as a subscription has a monthly plan, a yearly plan, or
 * both. `amount`, `interval` and `stripe_price_id` hold the first plan (monthly when there are
 * two); the yearly plan beside a monthly one goes in these columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->bigInteger('yearly_amount')->nullable()->after('sale_amount');
            $table->string('stripe_yearly_price_id')->nullable()->after('stripe_price_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->dropIndex(['stripe_yearly_price_id']);
            $table->dropColumn(['yearly_amount', 'stripe_yearly_price_id']);
        });
    }
};
