<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin-set, per-member exemption from the "k active directs unlocks level k" rule (see PlanEngine::invest()) —
 * for founder/company accounts whose level income the business wants to run at all 12 levels regardless of
 * their own direct-referral count. Defaults to false for every existing and new member; visible and editable
 * from the admin panel like `blocked`, never hidden from admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('level_unlock_exempt')->default(false)->after('blocked');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('level_unlock_exempt'));
    }
};
