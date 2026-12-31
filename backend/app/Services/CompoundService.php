<?php

namespace App\Services;

use App\Models\User;
use App\Support\Money;
use App\Support\PlanException;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Automatic compounding — the company spreadsheet ("Compounding Calculator" and its three "after 25 / 50 days" tabs).
 *
 * Every compounding ORDER grows independently (its principal lot is tagged with its order_id). Each trading day
 * the interest is roiPct % × that order's principal — it does NOT auto-route anywhere: it just accumulates in
 * orders.pending_interest, undecided, for as many days as the member leaves it there. Whenever the member likes,
 * decideInterest() lets them act on that order's accumulated pending_interest:
 *   · "transfer": it is paid to the income wallet (capped by the 2X / 5X earning cap) and the bucket resets to 0
 *   · "compound": it is folded into the order's principal lot (the base grows) and the bucket resets to 0
 *       → $100 kept compounding every day: 105, 110.25, 115.76 … after 25 days 338.64
 * On day 25 the order's principal finishes its cycle. Instead of letting its value expire (vanish), the whole
 * order FREEZES ("matured"): its current total (the principal lot, plus any pending_interest never decided on)
 * is parked in orders.matured_balance and it earns nothing further, until the member either withdraws it
 * (withdrawOrder) or starts a brand-new 25-day cycle on it (recompound) — see those two methods below. The
 * FIRST time an order is re-compounded, the original purchase amount is forfeited rather than carried into
 * cycle 2 — only the growth above it becomes cycle 2's principal — so the same principal doesn't keep
 * compounding cycle after cycle; later re-compounds (cycle 3, 4, ...) carry their full matured total forward.
 * On top of that, every cycle after the first has each trading day's interest reduced by whatever that SAME
 * order's previous cycle earned on its own equivalent trading day (day 1 vs. day 1, day 2 vs. day 2, ...,
 * floored at zero) — see orders.cycle / compound_ledger.cycle+cycle_day and accrueOrder() below.
 * A still-running order cannot be withdrawn early at all; see withdrawOrder() for why.
 * Saturday and Sunday are not trading days: no interest, and the lot does not age.
 * The purchase day itself is trading day 1 (if it's a trading day) — released at the admin's configured
 * roiCreditHour, the same moment as every other day, not the day after. Every order tracks this on its own
 * (orders.compound_through), independently of any other compounding package the same member has running —
 * see openLot()'s compound_through initialisation and accrueOrder() below.
 *
 * Pending interest is a balance on paper. It is not realised income until it is paid out — via decideInterest()
 * "transfer", or via withdrawOrder() — so only paid-out interest is trimmed to the earning cap. withdrawOrder()
 * never pays out the principal itself: only the growth above the original purchase amount is credited (as
 * capped "roi").
 *
 * The job is idempotent (compound_ledger is unique per order and day) and catches up on days a stopped server missed.
 */
class CompoundService
{
    public function __construct(private PlanEngine $plan) {}

    private function tz(): string { return Settings::get('timezone'); }

    public function today(?Carbon $now = null): string
    {
        return ($now ?? Carbon::now())->copy()->setTimezone($this->tz())->toDateString();
    }

    /** Called when a compounding package is bought. */
    public function openLot(int $userId, $amount, ?int $orderId): void
    {
        $s = Settings::all();
        $cycle = max(1, (int) ($s['roiDays'] ?: 25));
        $today = $this->today();
        DB::table('compound_lots')->insert([
            'user_id' => $userId, 'order_id' => $orderId, 'amount' => Money::r($amount), 'is_principal' => true,
            'created_on' => $today, 'days_left' => $cycle,
        ]);
        // every order starts its own clock one day early, so its purchase day itself is trading day 1
        // (released at the usual roiCreditHour, same as every day after it) — see accrueOrder(). This is
        // per-ORDER, not per-member: a second (or later) compounding package never has to wait on whatever
        // position an older package's own clock already happens to be at.
        if ($orderId) DB::table('orders')->where('id', $orderId)->update(['compound_through' => Carbon::parse($today)->subDay()->toDateString()]);
    }

    /** Live balance of the member's compounding lots, plus any matured orders waiting on a withdraw/re-compound decision. */
    public function balance(int $userId): string
    {
        $live = DB::table('compound_lots')->where('user_id', $userId)->where('days_left', '>', 0)->sum('amount');
        $matured = DB::table('orders')->where('user_id', $userId)->where('option', 'Compounding')->where('status', 'matured')->sum('matured_balance');
        return Money::r(Money::add($live ?: '0', $matured ?: '0'));
    }

    /** Daily job for every running compounding order that still has a live principal lot. @return int number of order-days processed */
    public function accrue(?Carbon $now = null): int
    {
        $now ??= Carbon::now();
        $today = $this->plan->creditBoundary($now)->toDateString();   // respects roiCreditHour — same release moment as PlanEngine::accrue()
        $done = 0;
        $orderIds = DB::table('orders')->where('option', 'Compounding')->where('status', 'running')
            ->whereNotNull('compound_through')->where('compound_through', '<', $today)->pluck('id');
        foreach ($orderIds as $id) $done += $this->accrueOrder((int) $id, $today);
        return $done;
    }

    /**
     * Process every missing day up to $today for ONE compounding order (or, with $maxDays, stop after that
     * many trading days — used by fastForward()). Entirely independent of any other order the same member
     * has — each order ages, matures and is released on its own clock (orders.compound_through).
     */
    public function accrueOrder(int $orderId, string $today, ?int $maxDays = null): int
    {
        return DB::transaction(function () use ($orderId, $today, $maxDays) {
            $o = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            if (! $o || $o->option !== 'Compounding' || $o->status !== 'running' || ! $o->compound_through) return 0;
            $u = User::find($o->user_id);
            if (! $this->plan->isActive($u)) return 0;
            $lot = DB::table('compound_lots')->where('order_id', $orderId)->where('is_principal', 1)->where('days_left', '>', 0)->lockForUpdate()->first();
            if (! $lot) return 0;   // already matured/expired by some other path

            $s = Settings::all();
            $tz = $s['timezone'];
            $rate = $s['roiPct'];
            $amount = $lot->amount;
            $daysLeft = (int) $lot->days_left;
            $pending = Money::r($o->pending_interest);
            $processed = 0;
            $matured = false;
            $maturedTotal = '0.00';
            $day = Carbon::parse($o->compound_through, $tz);
            $end = Carbon::parse($today, $tz);
            $cycle = (int) $o->cycle;
            $cycleDay = (int) $o->paid_days;   // trading days already processed THIS cycle (0 right after a re-compound)

            while ($day->lt($end) && ($maxDays === null || $processed < $maxDays)) {
                $day = $day->copy()->addDay();
                $ds = $day->toDateString();
                if (! Market::isTradingDay($day->copy()->setTime(12, 0))) continue;   // weekend: no interest, the lot does not age

                $rawInterest = Money::pct($amount, $rate);
                $cycleDay++;
                $interest = $rawInterest;
                if ($cycle > 1) {
                    // member-requested: a later cycle's day N interest has the SAME order's previous cycle's
                    // day N interest subtracted from it, trading-day-index to trading-day-index (not calendar
                    // date to date, since weekends/cycle lengths don't line up the same way across cycles)
                    $priorInterest = DB::table('compound_ledger')->where('order_id', $orderId)->where('cycle', $cycle - 1)->where('cycle_day', $cycleDay)->value('interest');
                    if ($priorInterest !== null) {
                        $interest = Money::cmp($rawInterest, $priorInterest) > 0 ? Money::sub($rawInterest, $priorInterest) : '0.00';
                    }
                }
                $pending = Money::add($pending, $interest);
                $daysLeft--;
                DB::table('orders')->where('id', $orderId)->increment('paid_days');
                $processed++;

                $expiring = '0.00';
                if ($daysLeft <= 0) {
                    $matured = true;
                    $maturedTotal = Money::add($amount, $pending);   // sweep any undecided interest in — nothing is lost
                    $pending = '0.00';
                    $expiring = $maturedTotal;
                }
                DB::table('compound_ledger')->insertOrIgnore([
                    'user_id' => $o->user_id, 'order_id' => $orderId, 'day' => $ds, 'cycle' => $cycle, 'cycle_day' => $cycleDay, 'mode' => 'pending',
                    'opening' => $amount, 'interest' => $interest, 'expiring' => $expiring, 'closing' => $matured ? '0.00' : $amount,
                ]);
                if ($matured) break;   // this order is done — nothing more to walk for it
            }

            DB::table('compound_lots')->where('id', $lot->id)->update(['days_left' => max(0, $daysLeft)]);
            if ($matured) {
                DB::table('orders')->where('id', $orderId)->update(['status' => 'matured', 'matured_balance' => $maturedTotal, 'pending_interest' => '0.00', 'compound_through' => $day->toDateString()]);
            } else {
                // $day, not $end: when $maxDays stops the loop early (fastForward), $end is an arbitrary far-future
                // bound with room to run, not where processing actually stopped — using it here would silently
                // skip this order for real-time accrue() until the clock catches up to that artificial date.
                DB::table('orders')->where('id', $orderId)->update(['pending_interest' => $pending, 'compound_through' => $day->toDateString()]);
            }
            Snapshot::forget($o->user_id);
            return $processed;
        });
    }

    /**
     * Member-initiated: decide what happens to one still-running order's accumulated, undecided pending_interest —
     * "transfer" pays it to the income wallet (capped by the earning cap); "compound" folds it into the order's
     * principal lot, so tomorrow's interest is calculated on the bigger base. Either way the bucket resets to 0.
     */
    public function decideInterest(int $userId, int $orderId, string $action): array
    {
        if (! in_array($action, ['transfer', 'compound'], true)) throw new PlanException('Choose "transfer to income wallet" or "keep compounding".');
        return DB::transaction(function () use ($userId, $orderId, $action) {
            $o = DB::table('orders')->where('id', $orderId)->where('user_id', $userId)->lockForUpdate()->first();
            if (! $o || $o->option !== 'Compounding') throw new PlanException('Compounding package not found.');
            if ($o->status !== 'running') throw new PlanException('This package has no pending interest to decide on right now.');

            $amount = Money::r($o->pending_interest);
            if (! Money::pos($amount)) throw new PlanException('No interest has accumulated on this package yet.');

            if ($action === 'transfer') {
                $credited = $this->plan->credit($userId, 'roi', $amount, 'Compounding interest transferred · ' . $o->ref, null, null, $orderId);
                DB::table('orders')->where('id', $orderId)->update(['pending_interest' => '0.00']);
            } else {
                $lot = DB::table('compound_lots')->where('order_id', $orderId)->where('is_principal', 1)->where('days_left', '>', 0)->lockForUpdate()->first();
                if (! $lot) throw new PlanException('This package has no active principal lot to compound into.');
                DB::table('compound_lots')->where('id', $lot->id)->update(['amount' => Money::add($lot->amount, $amount)]);
                DB::table('orders')->where('id', $orderId)->update(['pending_interest' => '0.00']);
                $credited = '0.00';
            }

            // the daily schedule shown to the member otherwise keeps showing these days as still "pending"
            // forever, with closing == opening even once "compound" has in fact grown the base — resolve the
            // day(s) this decision covers: label them with what actually happened, and for "compound", reflect
            // the fold on the most recent of them (the moment the base actually grew).
            $pending = DB::table('compound_ledger')->where('order_id', $orderId)->where('mode', 'pending')->orderBy('day')->get();
            if ($pending->isNotEmpty()) {
                DB::table('compound_ledger')->where('order_id', $orderId)->where('mode', 'pending')->update(['mode' => $action]);
                if ($action === 'compound') {
                    $last = $pending->last();
                    DB::table('compound_ledger')->where('id', $last->id)->update(['closing' => Money::add($last->opening, $amount)]);
                }
            }

            Snapshot::forget($userId);
            return ['orderId' => $orderId, 'action' => $action, 'amount' => $amount, 'credited' => $credited];
        });
    }

    /**
     * Member-initiated: cash out one compounding order's frozen total, once it has matured (its full cycle is
     * done). Early withdrawal — while still "running" — is not available at all, for any order: a member
     * repeatedly choosing "keep compounding" could otherwise grow the base well past the original purchase
     * amount, then cash out for that growth while forfeiting only the (comparatively small) original principal.
     * The original principal is NEVER paid out to the member (it is forfeited); only the growth above it is
     * "roi" income (capped) — UNLESS recompound() already forfeited that principal on an earlier cycle, in
     * which case it is gone already and the ENTIRE matured total here is growth (see principal_forfeited).
     */
    public function withdrawOrder(int $userId, int $orderId): array
    {
        return DB::transaction(function () use ($userId, $orderId) {
            $o = DB::table('orders')->where('id', $orderId)->where('user_id', $userId)->lockForUpdate()->first();
            if (! $o || $o->option !== 'Compounding') throw new PlanException('Compounding package not found.');
            if ($o->status === 'closed') throw new PlanException('This package has already been withdrawn.');
            if ($o->status !== 'matured') throw new PlanException('This package can only be withdrawn once its ' . $o->days . '-day cycle fully matures — early withdrawal is not available.');

            $value = $o->matured_balance;   // pending_interest was already swept into matured_balance at maturity time
            $baseline = $o->principal_forfeited ? '0.00' : $o->amount;
            $growth = Money::cmp($value, $baseline) > 0 ? Money::sub($value, $baseline) : '0.00';
            if (! Money::pos($growth)) throw new PlanException('Nothing to withdraw yet — only the growth above your original ' . Money::r($baseline) . ' investment can be withdrawn; the principal itself is not paid out.');

            DB::table('orders')->where('id', $orderId)->update(['status' => 'closed', 'matured_balance' => null, 'pending_interest' => '0.00']);

            $credited = $this->plan->credit($userId, 'roi', $growth, 'Compounding growth withdrawn · ' . $o->ref, null, null, $orderId);

            Snapshot::forget($userId);
            return ['orderId' => $orderId, 'value' => $value, 'growthCredited' => $credited];
        });
    }

    /**
     * Member-initiated: start a brand-new 25-day cycle on a matured package, using its frozen total as the new
     * principal. The VERY FIRST time this happens on an order (cycle 1 → cycle 2), the original purchase amount
     * is forfeited first — only the growth above it carries into cycle 2 as the new principal — so the same
     * principal doesn't keep compounding cycle after cycle. Later re-compounds on the same order (cycle 2 → 3,
     * 3 → 4, ...) carry their full matured total forward as before, with nothing forfeited again. orders.amount
     * itself is NEVER touched here — it stays the permanent "how much was originally invested" bookkeeping value
     * (relied on elsewhere, e.g. the invested-total-equals-sum-of-orders check) — only the principal_forfeited
     * flag changes, which is what withdrawOrder() actually uses to tell whether that principal is still owed.
     */
    public function recompound(int $userId, int $orderId): array
    {
        return DB::transaction(function () use ($userId, $orderId) {
            $o = DB::table('orders')->where('id', $orderId)->where('user_id', $userId)->lockForUpdate()->first();
            if (! $o || $o->option !== 'Compounding') throw new PlanException('Compounding package not found.');
            if ($o->status !== 'matured') throw new PlanException('This package is not ready to re-compound yet — it must finish its current cycle first.');

            $s = Settings::all();
            $cycle = max(1, (int) ($s['roiDays'] ?: 25));
            $value = $o->matured_balance;
            if (! Money::pos($value)) throw new PlanException('Nothing to re-compound.');

            $principal = $value;
            if (! $o->principal_forfeited && Money::pos($o->amount)) {
                $forfeit = Money::cmp($value, $o->amount) > 0 ? $o->amount : $value;
                $principal = Money::sub($value, $forfeit);
                DB::table('deductions')->insert(['user_id' => $userId, 'withdrawal_id' => null, 'type' => 'recompound_forfeit', 'note' => 'Original principal forfeited on re-compound · ' . $o->ref, 'amount' => $forfeit, 'status' => 'Deducted', 'created_at' => Carbon::now()]);
            }

            $today = $this->today();
            DB::table('compound_lots')->insert(['user_id' => $userId, 'order_id' => $orderId, 'amount' => $principal, 'is_principal' => true, 'created_on' => $today, 'days_left' => $cycle]);
            // a fresh cycle is its own "purchase day" too — same one-day-early start as openLot()
            DB::table('orders')->where('id', $orderId)->update([
                'status' => 'running', 'matured_balance' => null, 'pending_interest' => '0.00', 'pct' => $s['roiPct'], 'days' => $cycle, 'paid_days' => 0,
                'compound_through' => Carbon::parse($today)->subDay()->toDateString(),
                'principal_forfeited' => true,
                'cycle' => ((int) $o->cycle) + 1,   // so accrueOrder() compares this cycle's day N against THIS cycle's own day N, one cycle back
            ]);

            Snapshot::forget($userId);
            return ['orderId' => $orderId, 'principal' => $principal, 'through' => $today];
        });
    }

    /**
     * TEST TOOL (admin panel only): instantly process N more trading days of compounding for one member, across
     * all of their compounding orders at once — each order still advances up to $days trading days entirely on
     * its own clock (see accrueOrder() above), so one order maturing early never shortchanges another.
     */
    public function fastForward(int $userId, int $days): array
    {
        $days = max(1, min(400, (int) $days));
        $orderIds = DB::table('orders')->where('user_id', $userId)->where('option', 'Compounding')->where('status', 'running')
            ->whereNotNull('compound_through')->pluck('id');
        if ($orderIds->isEmpty()) throw new PlanException('This member has no compounding package.');
        $processed = 0;
        foreach ($orderIds as $orderId) {
            $through = DB::table('orders')->where('id', $orderId)->value('compound_through');
            $farFuture = Carbon::parse($through)->addDays($days * 3 + 30)->toDateString();   // a bound the day-count never actually reaches
            $processed += $this->accrueOrder((int) $orderId, $farFuture, $days);
        }
        if ($processed === 0) throw new PlanException('Nothing to advance — the member may be blocked, have no investment, or all lots already expired.');
        return ['userId' => $userId, 'processedDays' => $processed, 'balance' => $this->balance($userId)];
    }
}
