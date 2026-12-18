<?php

namespace App\Services;

use App\Models\User;
use App\Support\Money;
use App\Support\Phone;
use App\Support\PlanException;
use App\Support\Settings;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * The New Era Trading compensation engine.
 *
 *  · ROI           — roiPct % of each package per trading day (Mon–Fri) for roiDays (25) days, run by `php artisan net:accrue`.
 *                    Simple interest: paid to the income wallet. Compounding: added to a compounding balance (see CompoundService).
 *  · Direct income — directPct % of a direct member's joining package → sponsor
 *  · Retopup       — retopupPct % of a direct member's later packages → sponsor
 *  · Level income  — levelPct[k-1] % of EVERY investment (joining + retopup) made by a member k levels below, k = 1…12
 *                    (L1 2%, L2 1%, L3–L12 0.2%). Level k is unlocked only when the receiver has ≥ k active direct referrals.
 *  · Earning cap   — capNonWorking (2X) × invested; capWorking (5X) once the member's level-1 business (the money their direct
 *                    referrals have invested) reaches capBusinessMultiple (5) × their own investment  [capMode = 'business']
 *  · Amounts       — joining / retopup in multiples of joinMultiple ($5)
 *
 * Every balance change happens inside a DB transaction with row locks and is written to a ledger.
 */
class PlanEngine
{
    public const INCOME_TYPES = ['roi', 'direct', 'retopup', 'level'];

    /* ------------------------------------------------------------------ helpers */

    public function isActive(?User $u): bool
    {
        return $u && $u->role === 'member' && ! $u->blocked && Money::pos($u->invested);
    }

    public function activeDirects(int $userId): int
    {
        return User::where('sponsor_id', $userId)->where('role', 'member')->where('blocked', false)->where('invested', '>', 0)->count();
    }

    /**
     * The calendar-day boundary up to which a completed trading day's ROI/compounding interest is released.
     * Normally this is just "today" (so yesterday's completed day is released right after midnight) — but it
     * stays rolled back to "yesterday" for anyone checking before roiCreditHour (company timezone) that day,
     * so every member is released at the same configurable wall-clock moment instead of always at 00:00.
     * Shared with CompoundService so both engines release on the same schedule.
     */
    public function creditBoundary(?Carbon $now = null): Carbon
    {
        $s = Settings::all();
        $hour = max(0, min(23, (int) ($s['roiCreditHour'] ?? 0)));
        $minute = max(0, min(59, (int) ($s['roiCreditMinute'] ?? 0)));
        $local = ($now ?? Carbon::now())->copy()->setTimezone($s['timezone']);
        $today = $local->copy()->startOfDay();
        if ($local->lt($today->copy()->setTime($hour, $minute))) $today = $today->subDay();
        return $today;
    }

    /**
     * Direct/retopup/level income that would go to a sponsor or upline who isn't active (no package bought yet,
     * or blocked) is never credited to anyone — this logs it as a deduction instead, so it shows up as money the
     * company kept rather than silently vanishing. $inactiveUserId is who would have earned it.
     */
    private function recordForfeit(int $inactiveUserId, string $amount, string $note): void
    {
        if (! Money::pos($amount)) return;
        DB::table('deductions')->insert(['user_id' => $inactiveUserId, 'withdrawal_id' => null, 'type' => 'referral_forfeit', 'note' => $note, 'amount' => $amount, 'status' => 'Deducted', 'created_at' => Carbon::now()]);
    }

    /** Level-1 business: what the member's active direct referrals have invested in total. */
    public function directBusiness(int $userId): string
    {
        return Money::r(User::where('sponsor_id', $userId)->where('role', 'member')->where('blocked', false)->where('invested', '>', 0)->sum('invested'));
    }

    /**
     * "Working" unlocks the 5X cap. Default rule (guide, terms #4): the level-1 business is at least capBusinessMultiple (5) times
     * the member's own investment. Alternative (capMode = 'directs'): at least capDirectsRequired active direct referrals.
     */
    public function isWorking(int $userId): bool
    {
        $s = Settings::all();
        if (($s['capMode'] ?? 'business') === 'directs') return $this->activeDirects($userId) >= (int) $s['capDirectsRequired'];
        $invested = User::where('id', $userId)->value('invested');
        if (! Money::pos($invested)) return false;
        return Money::cmp($this->directBusiness($userId), Money::mul($invested, $s['capBusinessMultiple'] ?? 5)) >= 0;
    }

    /**
     * How much capped income (roi/direct/retopup/level) this member has ever actually earned, for the earning
     * cap. Built from the wallet balance plus whatever legitimately left it (withdrawals, P2P sent) rather than
     * a raw sum of INCOME_TYPES credits — a withdrawal/transfer is a wash (money leaves the wallet, the same
     * amount joins this total, so it never shrinks the cap just because the money was taken out), but an
     * admin-deduct correction (e.g. reversing a mistaken early withdrawal) is not, so it correctly shrinks this
     * total too, without needing its own bookkeeping against the cap. A rejected withdrawal's "refund" credit
     * is included in the same netting — it cancels its own "withdrawal" debit (the money never really left),
     * rather than being counted as newly-earned income on top of the wallet balance it already restored.
     * "purchase" (a retired feature — packages could once be bought straight from the income wallet, not just
     * the purchase wallet) is included too: that money was genuinely earned and then spent, not reversed, so
     * it must stay counted, exactly like a withdrawal or an outbound P2P transfer.
     */
    public function incomeTotal(int $userId): string
    {
        $u = User::find($userId);
        if (! $u) return '0.00';
        $paidOut = DB::table('ledger')->where('user_id', $userId)->whereIn('type', ['withdrawal', 'transfer', 'refund', 'purchase'])->sum('amount');
        return Money::sub($u->wallet, $paidOut);
    }

    /** @return array{cap:string, used:string, left:string, pct:float, mult:float, working:bool, unlimited:bool} */
    public function capInfo(User $u): array
    {
        $s = Settings::all();
        $directs = $this->activeDirects($u->id);
        $working = $this->isWorking($u->id);
        $mult = (float) ($working ? $s['capWorking'] : $s['capNonWorking']);
        $used = $this->incomeTotal($u->id);
        $biz = $this->directBusiness($u->id);
        $need = Money::mul($u->invested, $s['capBusinessMultiple'] ?? 5);
        $extra = ['directs' => $directs, 'directBusiness' => $biz, 'businessNeeded' => $need, 'mode' => $s['capMode'] ?? 'business'];
        if ($mult <= 0) return ['cap' => '0.00', 'used' => $used, 'left' => '0.00', 'pct' => 0, 'mult' => $mult, 'working' => $working, 'unlimited' => true] + $extra;
        $cap = Money::mul($u->invested, $mult);
        $left = Money::cmp($cap, $used) > 0 ? Money::sub($cap, $used) : '0.00';
        $pct = Money::pos($cap) ? min(100, round(Money::f($used) / Money::f($cap) * 100, 2)) : 0;
        return ['cap' => $cap, 'used' => $used, 'left' => $left, 'pct' => $pct, 'mult' => $mult, 'working' => $working, 'unlimited' => false] + $extra;
    }

    /** Credit the income wallet (income types are trimmed to the earning cap). Returns the amount actually credited. */
    public function credit(int $userId, string $type, $amount, string $note, ?int $fromId = null, ?CarbonInterface $at = null, ?int $orderId = null): string
    {
        $amount = Money::r($amount);
        if (! Money::pos($amount)) return '0.00';
        $u = User::lockForUpdate()->findOrFail($userId);
        if (in_array($type, self::INCOME_TYPES, true)) {
            $c = $this->capInfo($u);
            if (! $c['unlimited']) {
                if (! Money::pos($c['left'])) return '0.00';
                if (Money::cmp($amount, $c['left']) > 0) $amount = $c['left'];
            }
        }
        $u->wallet = Money::add($u->wallet, $amount);
        $u->save();
        Snapshot::forget($userId);
        DB::table('ledger')->insert([
            'user_id' => $userId, 'type' => $type, 'amount' => $amount, 'note' => $note,
            'from_id' => $fromId, 'order_id' => $orderId, 'created_at' => $at ?? Carbon::now(),
        ]);
        return $amount;
    }

    public function debit(User $u, string $type, $amount, string $note): void
    {
        $u->wallet = Money::sub($u->wallet, $amount);
        $u->save();
        Snapshot::forget($u->id);
        DB::table('ledger')->insert(['user_id' => $u->id, 'type' => $type, 'amount' => Money::sub('0', $amount), 'note' => $note, 'created_at' => Carbon::now()]);
    }

    /** Purchase-wallet movement (amount may be negative). */
    public function walletMove(User $u, string $type, $amount, string $note): void
    {
        $u->purchase_wallet = Money::add($u->purchase_wallet, $amount);
        $u->save();
        Snapshot::forget($u->id);
        DB::table('wallet_ledger')->insert(['user_id' => $u->id, 'type' => $type, 'amount' => Money::r($amount), 'balance' => $u->purchase_wallet, 'note' => $note, 'created_at' => Carbon::now()]);
    }

    private function inBinarySubtree(int $rootId, int $id): bool
    {
        $cur = User::find($id);
        while ($cur) {
            if ($cur->id === $rootId) return true;
            $cur = $cur->parent_id ? User::find($cur->parent_id) : null;
        }
        return false;
    }

    /** Joining / retopup amounts: at least minJoin and a multiple of joinMultiple ($5, $10, $15 …). */
    public function checkAmount($amount, string $label = 'amount'): void
    {
        $s = Settings::all();
        if (Money::cmp($amount, $s['minJoin']) < 0) throw new PlanException('Minimum ' . $label . ' is ' . $s['currency'] . (float) $s['minJoin'] . '.');
        if (bccomp(bcmod(Money::r($amount), '1', 2), '0', 2) !== 0) {
            throw new PlanException(ucfirst($label) . ' must be a whole number, no cents (e.g. ' . $s['currency'] . ($s['minJoin'] + 1) . ', ' . $s['currency'] . ($s['minJoin'] + 2) . '…).');
        }
    }

    /* ------------------------------------------------------------------ registration */

    /**
     * @param array{name:string,email:string,password:string,phone?:string,sponsorCode?:string,leg?:string,parentId?:int|string,amount?:float|string} $d
     */
    public function register(array $d, bool $root = false): User
    {
        $s = Settings::all();
        $amount = isset($d['amount']) && $d['amount'] !== '' && $d['amount'] !== null ? Money::r($d['amount']) : null;
        if ($amount !== null) $this->checkAmount($amount, 'joining amount');

        $email = strtolower(trim($d['email'] ?? ''));
        $phone = trim($d['phone'] ?? '');
        if (! preg_match('/^\d{10}$/', $phone)) throw new PlanException('Enter a valid 10-digit mobile number (digits only).');
        $phoneKey = Phone::key($phone);
        if ($phoneKey === null) throw new PlanException('Enter a valid 10-digit mobile number (digits only).');
        if (User::where('email', $email)->exists()) throw new PlanException('This email is already registered.');
        if (User::where('phone_key', $phoneKey)->exists()) throw new PlanException('This mobile number is already registered.');

        try {
            return $this->createMember($d, $root, $amount, $email, $phone, $phoneKey);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {   // two sign-ups racing for the same email / mobile
            throw new PlanException('This email or mobile number is already registered.');
        }
    }

    /** A random, unique, non-sequential 6-digit member ID (no prefix, so it gives away neither join order nor member count). */
    private static function generateCode(): string
    {
        do {
            $code = (string) random_int(100000, 999999);
        } while (User::where('code', $code)->exists());
        return $code;
    }

    private function createMember(array $d, bool $root, ?string $amount, string $email, string $phone, string $phoneKey): User
    {
        return DB::transaction(function () use ($d, $root, $amount, $email, $phone, $phoneKey) {
            $sponsor = null;
            if (! $root) {
                $sponsor = User::where('code', strtoupper(trim($d['sponsorCode'] ?? '')))->where('role', 'member')->lockForUpdate()->first();
                if (! $sponsor) throw new PlanException('Invalid sponsor code.');
            }

            $u = User::create([
                'name' => trim($d['name']), 'email' => $email, 'password' => $d['password'],
                'phone' => $phone, 'phone_key' => $phoneKey, 'role' => 'member', 'joined_at' => Carbon::now(),
                'txn_pin' => ! empty($d['pin']) ? Hash::make($d['pin']) : null,   // set at registration (the register form now requires it)
            ]);
            $u->code = self::generateCode();

            if ($sponsor) {
                $leg = ($d['leg'] ?? 'left') === 'right' ? 'right' : 'left';
                $col = $leg . '_id';
                $parent = null;
                if (! empty($d['parentId'])) {
                    $wanted = User::lockForUpdate()->find((int) $d['parentId']);
                    if ($wanted && ! $wanted->$col && $this->inBinarySubtree($sponsor->id, $wanted->id)) $parent = $wanted;
                }
                if (! $parent) {                                    // extreme-leg auto placement
                    $parent = $sponsor;
                    while ($parent->$col) $parent = User::lockForUpdate()->find($parent->$col);
                }
                $parent->$col = $u->id;
                $parent->save();
                $u->sponsor_id = $sponsor->id;
                $u->parent_id = $parent->id;
                $u->leg = $leg;
            }
            $u->save();

            if ($amount !== null) $this->invest($u->id, $amount);
            return $u->fresh();
        });
    }

    /* ------------------------------------------------------------------ packages */

    /** Joining / retopup package + direct or retopup income to the sponsor. */
    public function invest(int $userId, $amount, string $option = 'Investment'): array
    {
        $s = Settings::all();
        $amount = Money::r($amount);
        $this->checkAmount($amount, 'package amount');

        return DB::transaction(function () use ($userId, $amount, $option, $s) {
            $u = User::lockForUpdate()->findOrFail($userId);
            $retopup = Money::pos($u->invested);
            $u->invested = Money::add($u->invested, $amount);
            $u->save();

            $now = Carbon::now();
            $orderId = DB::table('orders')->insertGetId([
                'ref' => 'TMP-' . uniqid(), 'user_id' => $u->id, 'amount' => $amount, 'kind' => $retopup ? 'Retopup' : 'Joining',
                'option' => $option, 'pct' => $s['roiPct'], 'days' => (int) $s['roiDays'], 'steps' => 0, 'paid_days' => 0,
                'status' => $s['roiPct'] > 0 ? 'running' : 'active', 'created_at' => $now,
            ]);
            DB::table('orders')->where('id', $orderId)->update(['ref' => ($option === 'Compounding' ? 'CMP-' : 'ROI-') . (1000 + $orderId)]);
            // compounding package: the amount becomes a lot that earns (and compounds) for the cycle — see CompoundService
            if ($option === 'Compounding' && $s['roiPct'] > 0) app(CompoundService::class)->openLot($u->id, $amount, $orderId);

            if ($u->sponsor_id) {
                $sp = User::find($u->sponsor_id);
                $label = ' #' . $u->code . ' (' . $s['currency'] . $amount . ')';
                if ($this->isActive($sp)) {
                    $retopup
                        ? $this->credit($sp->id, 'retopup', Money::pct($amount, $s['retopupPct']), 'Retopup Income' . $label, $u->id)
                        : $this->credit($sp->id, 'direct', Money::pct($amount, $s['directPct']), 'Direct Referral Income' . $label, $u->id);
                } elseif ($sp) {
                    $this->recordForfeit($sp->id, Money::pct($amount, $retopup ? $s['retopupPct'] : $s['directPct']),
                        ($retopup ? 'Retopup' : 'Direct Referral') . ' Income forfeited — sponsor #' . $sp->code . ' is not active (no package bought yet, or blocked)' . $label);
                }
            }

            // 12-level income on this investment (joining AND retopup), starting one generation above the
            // immediate sponsor — that sponsor already earns direct/retopup income on this same investment
            // (above), so is excluded here entirely. Level k pays levelPct[k-1] %, unlocked only when the
            // receiver has ≥ k active direct referrals (12 directs → all 12 levels) — unless the receiver has
            // the admin-set level_unlock_exempt flag (founder/company accounts).
            $cur = $u;
            if ($cur->sponsor_id) {
                $cur = User::find($cur->sponsor_id);   // the immediate sponsor — skipped, paid separately above
                foreach ($s['levelPct'] as $i => $pct) {
                    if (! $cur->sponsor_id) break;
                    $cur = User::find($cur->sponsor_id);
                    $lvl = $i + 1;
                    if ($pct <= 0) continue;
                    if (! $this->isActive($cur)) {
                        $this->recordForfeit($cur->id, Money::pct($amount, $pct),
                            'Level ' . $lvl . ' income forfeited — #' . $cur->code . ' is not active (no package bought yet, or blocked) #' . $u->code . ' (' . $s['currency'] . $amount . ')');
                        continue;
                    }
                    if ($s['levelUnlockPerLevel'] && ! $cur->level_unlock_exempt && $this->activeDirects($cur->id) < $lvl) continue;
                    $this->credit($cur->id, 'level', Money::pct($amount, $pct), 'Level ' . $lvl . ' income #' . $u->code . ' (' . $s['currency'] . $amount . ')', $u->id, null, $orderId);
                }
            }

            // team business per binary leg (shown in the genealogy; no binary payout in this plan)
            $child = $u;
            $anc = $u->parent_id ? User::lockForUpdate()->find($u->parent_id) : null;
            while ($anc) {
                $col = $child->leg === 'left' ? 'left_bv' : 'right_bv';
                $anc->$col = Money::add($anc->$col, $amount);
                $anc->save();
                $child = $anc;
                $anc = $anc->parent_id ? User::lockForUpdate()->find($anc->parent_id) : null;
            }
            return ['amount' => $amount, 'retopup' => $retopup, 'orderId' => $orderId];
        });
    }

    /**
     * Member buys a package — from the purchase wallet only (deposit USDT first), never from income, so every
     * package can always be traced back to a real deposit.
     * $mode: "simple" = the daily 5% is paid to the wallet · "compound" = the daily 5% is added to the compounding balance.
     */
    public function purchase(User $member, $amount, string $source, string $mode = 'simple'): array
    {
        if (! in_array($mode, ['simple', 'compound'], true)) throw new PlanException('Choose simple interest or compounding.');
        if ($source !== 'purchase') throw new PlanException('Packages can only be bought from the purchase wallet — deposit USDT first.');
        $s = Settings::all();
        $amount = Money::r($amount);
        $this->checkAmount($amount, 'package amount');

        return DB::transaction(function () use ($member, $amount, $mode, $s) {
            $u = User::lockForUpdate()->findOrFail($member->id);
            if (Money::cmp($u->purchase_wallet, $amount) < 0) throw new PlanException('Insufficient purchase wallet balance — deposit USDT first.');
            $this->walletMove($u, 'purchase', Money::sub('0', $amount), (Money::pos($u->invested) ? 'Retopup' : 'Joining') . ' package ' . $s['currency'] . $amount);
            return $this->invest($u->id, $amount, $mode === 'compound' ? 'Compounding' : 'Investment');
        });
    }

    /* ------------------------------------------------------------------ daily ROI */

    /**
     * Credits every ROI calendar day that is due (only trading days pay), back-dated to the day it was earned.
     * For an order created after `same_day_start` existed, the purchase day itself is trading day 1 (if it's a
     * trading day) — so a package bought any time today earns today's ROI, released at the same configured
     * roiCreditHour as every other day, same as everyone else (never ahead of that release moment just because
     * it was bought late in the day). Older orders keep counting their first day as the day after purchase,
     * exactly as before — this flag is set once, the first time accrue() ever touches a fresh order, and from
     * then on that order always uses whichever reference point it started with.
     * Level income is NOT paid on ROI — it is paid on investments (see invest()). Idempotent — safe to run as often as you like.
     */
    public function accrue(): int
    {
        $s = Settings::all();
        $tz = $s['timezone'];
        $now = Carbon::now();
        $today = $this->creditBoundary($now);
        $credits = 0;

        // simple-interest packages only; compounding packages are run by CompoundService below
        foreach (DB::table('orders')->where('status', 'running')->where('option', '!=', 'Compounding')->orderBy('id')->pluck('id') as $orderId) {
            DB::transaction(function () use ($orderId, $tz, $today, &$credits) {
                $o = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
                $purchaseDay = Carbon::parse($o->created_at)->setTimezone($tz)->startOfDay();
                $sameDayStart = (bool) $o->same_day_start;
                if (! $sameDayStart && $o->steps === 0 && $o->paid_days === 0) {
                    $sameDayStart = true;   // a fresh, never-touched order switches onto the same-day schedule permanently
                    DB::table('orders')->where('id', $orderId)->update(['same_day_start' => true]);
                }
                $base = $sameDayStart ? $purchaseDay->copy()->subDay() : $purchaseDay;

                $steps = $o->steps;
                $paid = $o->paid_days;
                $day = $base->copy()->addDays($steps);   // last calendar day already processed
                if (! $day->lt($today)) return;

                while ($day->lt($today)) {
                    $day = $day->copy()->addDay();
                    $steps++;
                    if (! Market::isTradingDay($day->copy()->setTime(12, 0))) continue;   // weekend: trading off, the day does not age into a paid day
                    if ($o->days && $paid >= $o->days) break;
                    $paid++;
                    $u = User::find($o->user_id);
                    if (! $this->isActive($u)) continue;

                    $when = $day->copy()->setTime(0, 1)->setTimezone('UTC');   // just after midnight, company timezone — same instant for everyone
                    $roi = $this->credit($u->id, 'roi', Money::pct($o->amount, $o->pct), 'ROI ' . (float) $o->pct . '% on ' . $o->ref . ' · trading day ' . $paid, null, $when, $o->id);
                    if (Money::pos($roi)) $credits++;
                }
                $status = ($o->days && $paid >= $o->days) ? 'closed' : $o->status;
                DB::table('orders')->where('id', $orderId)->update(['steps' => $steps, 'paid_days' => $paid, 'status' => $status]);
            });
        }
        return $credits + app(CompoundService::class)->accrue($now);
    }

    /**
     * TEST TOOL (admin panel only): instantly credit N more trading days of ROI for ONE simple-interest
     * package, instead of waiting for `net:accrue` to catch up with real time. Compounding packages are not
     * per-package (all of a member's lots are processed together) — see CompoundService::fastForward() for those.
     */
    public function fastForwardOrder(int $orderId, int $days): array
    {
        $days = max(1, min(400, (int) $days));
        return DB::transaction(function () use ($orderId, $days) {
            $o = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            if (! $o) throw new PlanException('Package not found.');
            if ($o->option === 'Compounding') throw new PlanException('This is a compounding package — use the compounding fast-forward instead.');
            if ($o->status !== 'running') throw new PlanException('This package is not running (status: ' . $o->status . ').');

            $tz = Settings::get('timezone');
            $purchaseDay = Carbon::parse($o->created_at)->setTimezone($tz)->startOfDay();
            $sameDayStart = (bool) $o->same_day_start;
            if (! $sameDayStart && $o->steps === 0 && $o->paid_days === 0) {
                $sameDayStart = true;
                DB::table('orders')->where('id', $orderId)->update(['same_day_start' => true]);
            }
            $base = $sameDayStart ? $purchaseDay->copy()->subDay() : $purchaseDay;

            $steps = $o->steps;
            $paid = $o->paid_days;
            $target = $paid + $days;
            $credited = 0;
            $day = $base->copy()->addDays($steps);

            while ($paid < $target) {
                if ($o->days && $paid >= $o->days) break;
                $day = $day->copy()->addDay();
                $steps++;
                if (! Market::isTradingDay($day->copy()->setTime(12, 0))) continue;
                $paid++;
                $u = User::find($o->user_id);
                if (! $this->isActive($u)) continue;

                $when = $day->copy()->setTime(0, 1)->setTimezone('UTC');
                $roi = $this->credit($u->id, 'roi', Money::pct($o->amount, $o->pct), 'ROI ' . (float) $o->pct . '% on ' . $o->ref . ' · trading day ' . $paid . ' (admin test fast-forward)', null, $when, $o->id);
                if (Money::pos($roi)) $credited++;
            }
            $status = ($o->days && $paid >= $o->days) ? 'closed' : $o->status;
            DB::table('orders')->where('id', $orderId)->update(['steps' => $steps, 'paid_days' => $paid, 'status' => $status]);
            return ['orderId' => $orderId, 'paidDays' => $paid, 'days' => (int) $o->days, 'credited' => $credited, 'status' => $status];
        });
    }
}
