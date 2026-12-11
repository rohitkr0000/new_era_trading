<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * orders.ever_compounded (added just before this) defaults to false for every pre-existing row, including
 * running orders that had already folded interest into their principal lot before this feature existed — a
 * grown lot (lot.amount > orders.amount) is only possible if a fold happened at some point, since a transfer
 * never grows the lot (see CompoundService's decideInterest / the accompanying tests). Those orders need the
 * flag set retroactively, or they would wrongly still be allowed an early withdrawal of their already-folded
 * growth.
 */
return new class extends Migration
{
    public function up(): void
    {
        // plain loop (not a raw JOIN...UPDATE) so this runs the same on every DB driver, including the sqlite
        // throwaway database the test suite migrates against
        DB::table('orders')->where('option', 'Compounding')->where('status', 'running')->orderBy('id')
            ->get(['id', 'amount'])->each(function ($o) {
                $live = DB::table('compound_lots')->where('order_id', $o->id)->where('is_principal', 1)->where('days_left', '>', 0)->sum('amount');
                if ($live && (float) $live > (float) $o->amount) {
                    DB::table('orders')->where('id', $o->id)->update(['ever_compounded' => true]);
                }
            });
    }

    public function down(): void
    {
        // not reversible (we don't know which of these were flagged by this backfill vs by real use afterward) — no-op
    }
};
