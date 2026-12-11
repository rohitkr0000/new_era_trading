<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Superseded within hours of being added: early withdrawal of a Compounding package is no longer available
 * at all (see CompoundService::withdrawOrder) regardless of whether interest was ever folded in, so the
 * fold-tracking flag this column held no longer has anything to gate.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'ever_compounded')) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('ever_compounded'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('orders', 'ever_compounded')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->boolean('ever_compounded')->default(false)->after('pending_interest');
            });
        }
    }
};
