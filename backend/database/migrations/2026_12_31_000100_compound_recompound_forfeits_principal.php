<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The FIRST time a matured compounding order is re-compounded, its original purchase amount is now forfeited
 * (see CompoundService::recompound) — only the growth above it carries into the new cycle as the principal —
 * so the same principal doesn't keep compounding cycle after cycle. orders.amount itself is deliberately left
 * untouched by that (it still permanently records how much the member originally invested, for the invested-
 * total / business-volume bookkeeping that already relies on it); this flag is the only thing that changes, so
 * withdrawOrder() knows to treat the ENTIRE matured total as growth from here on, instead of subtracting
 * orders.amount a second time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'principal_forfeited')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->boolean('principal_forfeited')->default(false)->after('matured_balance');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'principal_forfeited')) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('principal_forfeited'));
        }
    }
};
