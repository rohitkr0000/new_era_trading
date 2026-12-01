<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the compounding "day pointer" from one shared clock per MEMBER (users.compound_through) to one per
 * ORDER (orders.compound_through) — see CompoundService::accrueOrder(). With a single shared clock, a second
 * (or later) compounding package bought by a member who already has one running inherited whatever position
 * that older package's clock was already at, which could be well past the new package's own purchase day —
 * so it missed the same-day-start treatment and had to wait for the older package's next scheduled day instead
 * of its own. Each order now starts its own clock independently, so every package gets the same-day treatment,
 * regardless of how many other compounding packages that member already has.
 *
 * Existing running orders are backfilled from their owner's current users.compound_through, so nobody's
 * already-in-progress schedule changes — this only changes where new progress gets tracked from here on.
 * users.compound_through itself is left in place (not dropped) so no history is lost; it is simply unused by
 * new code.
 *
 * compound_ledger also gets an order_id column, because the daily job now writes one row per order per day
 * instead of one combined row per member per day — two packages earning on the same day must not collide
 * under the old (user_id, day) unique index (the second would have been silently dropped by insertOrIgnore).
 * Existing historical rows are left as order_id = null (frozen, combined-across-orders snapshots from before
 * this change); only new rows get a real order_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        // guarded with hasColumn() throughout: MySQL's ALTER TABLE auto-commits (it is not rolled back if a
        // later step in this same migration fails), so a retry after a partial failure must not redo what
        // already landed.
        if (! Schema::hasColumn('orders', 'compound_through')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->date('compound_through')->nullable()->after('same_day_start');
            });
        }

        if (! Schema::hasColumn('compound_ledger', 'order_id')) {
            // MySQL/InnoDB won't drop (user_id, day) while it's the only index backing the user_id foreign
            // key — give that key a plain index of its own first, in a separate ALTER TABLE, before dropping it.
            Schema::table('compound_ledger', function (Blueprint $t) {
                $t->index('user_id', 'compound_ledger_user_id_index');
            });
            Schema::table('compound_ledger', function (Blueprint $t) {
                $t->dropUnique(['user_id', 'day']);
                $t->foreignId('order_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
                $t->unique(['order_id', 'day']);
            });
        }

        // backfill: every currently-running compounding order starts from wherever its owner's shared
        // clock already was, preserving today's exact state — only new orders from here on get their own
        // independent "purchase day minus one" start (see CompoundService::openLot()). Safe to redo: it
        // only ever re-sets the same value a second time.
        $rows = DB::table('orders as o')->join('users as u', 'u.id', '=', 'o.user_id')
            ->where('o.option', 'Compounding')->where('o.status', 'running')->whereNotNull('u.compound_through')
            ->select('o.id as order_id', 'u.compound_through as ct')->get();
        foreach ($rows as $r) {
            DB::table('orders')->where('id', $r->order_id)->update(['compound_through' => $r->ct]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('compound_ledger', 'order_id')) {
            Schema::table('compound_ledger', function (Blueprint $t) {
                $t->dropUnique(['order_id', 'day']);
                $t->dropConstrainedForeignId('order_id');
            });
            Schema::table('compound_ledger', function (Blueprint $t) {
                $t->dropIndex('compound_ledger_user_id_index');
                $t->unique(['user_id', 'day']);
            });
        }
        if (Schema::hasColumn('orders', 'compound_through')) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('compound_through'));
        }
    }
};
