<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Early-withdrawing a compounding package only forfeits its ORIGINAL purchase amount — any growth already
 * folded into the principal via decideInterest('compound') comes out as paid "roi" at the same time. A member
 * who repeatedly chose "keep compounding" could grow the base well past the original purchase amount, then
 * cash out early for a profit while forfeiting only the (comparatively small) original principal. Once a
 * member has folded interest into a package even once, it now may only be withdrawn once it fully matures.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'ever_compounded')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->boolean('ever_compounded')->default(false)->after('pending_interest');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'ever_compounded')) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('ever_compounded'));
        }
    }
};
