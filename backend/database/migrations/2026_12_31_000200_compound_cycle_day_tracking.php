<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each re-compound now starts cycle 2, 3, ... on the same order (orders.cycle) and every daily schedule row
 * remembers which cycle it belongs to and which trading day of that cycle it is (compound_ledger.cycle /
 * cycle_day) — see CompoundService::accrueOrder(). This lets a later cycle's day N interest be compared
 * against the SAME order's previous cycle's day N interest (member-requested: day N of a new cycle has that
 * amount subtracted from it, trading-day-index to trading-day-index, not calendar-date to calendar-date,
 * since weekends don't line up the same way across cycles of possibly different lengths).
 *
 * Existing rows are backfilled per order using compound_ledger.expiring as the cycle-boundary marker: it is
 * only ever non-zero on the last day of a cycle (see accrueOrder()'s own $expiring logic), so the row right
 * after one bumps the cycle number and resets the day count back to 1. Rows with no order_id (pre-dating
 * per-order tracking, see compound_through_per_order) cannot be attributed to a cycle and are left as cycle 1.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'cycle')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->unsignedInteger('cycle')->default(1)->after('matured_balance');
            });
        }
        if (! Schema::hasColumn('compound_ledger', 'cycle')) {
            Schema::table('compound_ledger', function (Blueprint $t) {
                $t->unsignedInteger('cycle')->default(1)->after('day');
                $t->unsignedInteger('cycle_day')->nullable()->after('cycle');
            });
        }

        DB::table('compound_ledger')->whereNotNull('order_id')->orderBy('order_id')->orderBy('day')->orderBy('id')
            ->get(['id', 'order_id', 'expiring'])->groupBy('order_id')->each(function ($rows) {
                $cycle = 1;
                $cycleDay = 0;
                foreach ($rows as $r) {
                    $cycleDay++;
                    DB::table('compound_ledger')->where('id', $r->id)->update(['cycle' => $cycle, 'cycle_day' => $cycleDay]);
                    if ((float) $r->expiring > 0) { $cycle++; $cycleDay = 0; }
                }
                // whatever cycle this order ended up walking into (if it had already re-compounded for real
                // before this migration ran) is where its own orders.cycle counter should pick up from
                DB::table('orders')->where('id', $rows->first()->order_id)->where('cycle', 1)->update(['cycle' => $cycle]);
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('compound_ledger', 'cycle_day')) {
            Schema::table('compound_ledger', fn (Blueprint $t) => $t->dropColumn(['cycle', 'cycle_day']));
        }
        if (Schema::hasColumn('orders', 'cycle')) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('cycle'));
        }
    }
};
