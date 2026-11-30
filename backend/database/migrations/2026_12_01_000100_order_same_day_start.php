<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks a simple-interest order as having started its ROI schedule on the purchase day itself (trading day 1
 * credited same-day, at the usual roiCreditHour release, instead of the day after) — see PlanEngine::accrue().
 * Set once, the first time accrue() ever touches a fresh order; existing/running orders default to false, so
 * their already-in-progress schedule is completely unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->boolean('same_day_start')->default(false)->after('paid_days');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('same_day_start'));
    }
};
