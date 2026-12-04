<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Notifier;
use App\Services\PlanEngine;
use App\Services\Snapshot;
use App\Services\WalletService;
use App\Support\Audit;
use App\Support\Money;
use App\Support\PlanException;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Admin panel API (role = admin). */
class AdminController extends Controller
{
    public function __construct(private WalletService $wallet, private PlanEngine $plan) {}

    private function admin(Request $request): User
    {
        $u = $request->user();
        if (! $u->isAdmin()) abort(403, 'Admins only.');
        return $u;
    }

    public function block(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $u = User::where('role', 'member')->findOrFail($id);
        $u->blocked = (bool) $request->boolean('blocked');
        $u->save();
        if ($u->blocked) $u->tokens()->delete();
        Audit::log($u->blocked ? 'member.block' : 'member.unblock', $request->user(), 'user#' . $u->id, ['code' => $u->code]);
        return response()->json(['ok' => true]);
    }

    /** Founder/company-policy exemption from the "k active directs unlocks level k" rule — see PlanEngine::invest(). */
    public function levelExempt(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $u = User::where('role', 'member')->findOrFail($id);
        $u->level_unlock_exempt = (bool) $request->boolean('exempt');
        $u->save();
        Audit::log($u->level_unlock_exempt ? 'member.level-exempt-on' : 'member.level-exempt-off', $request->user(), 'user#' . $u->id, ['code' => $u->code]);
        return response()->json(['ok' => true]);
    }

    /**
     * Admin-initiated manual deduction from a member's wallet (income by default, or purchase) — for correcting
     * a mistake, recovering a wrongly-issued credit, or a policy penalty. A reason is required; it is stored on
     * the deduction itself (shown in Admin -> Company Wallet, same place as fees and forfeits) and audit-logged.
     */
    public function deduct(Request $request, int $id): JsonResponse
    {
        $admin = $this->admin($request);
        $d = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'note' => 'required|string|max:255',
            'source' => 'nullable|in:income,purchase',
        ]);
        $source = $d['source'] ?? 'income';
        $amount = Money::r($d['amount']);

        DB::transaction(function () use ($id, $amount, $source, $d, $admin) {
            $u = User::where('role', 'member')->lockForUpdate()->findOrFail($id);
            if ($source === 'purchase') {
                if (Money::cmp($u->purchase_wallet, $amount) < 0) throw new PlanException('Insufficient purchase wallet balance.');
                $this->plan->walletMove($u, 'admin-deduct', Money::sub('0', $amount), 'Admin deduction: ' . $d['note']);
            } else {
                if (Money::cmp($u->wallet, $amount) < 0) throw new PlanException('Insufficient income wallet balance.');
                $this->plan->debit($u, 'admin-deduct', $amount, 'Admin deduction: ' . $d['note']);
            }
            DB::table('deductions')->insert([
                'user_id' => $u->id, 'withdrawal_id' => null, 'type' => 'admin_deduction',
                'note' => $d['note'] . ' (by ' . $admin->name . ')', 'amount' => $amount, 'status' => 'Deducted', 'created_at' => Carbon::now(),
            ]);
            Audit::log('admin.deduct', $admin, 'user#' . $u->id, ['code' => $u->code, 'amount' => $amount, 'source' => $source, 'note' => $d['note']]);
        });

        return response()->json(['ok' => true]);
    }

    /**
     * Admin support tool: sign in as a member without ever knowing their password. Issues a short-lived
     * (1 hour) token for that member's own account; fully audit-logged. Never works on another admin.
     */
    public function impersonate(Request $request, int $id): JsonResponse
    {
        $admin = $this->admin($request);
        $u = User::where('role', 'member')->findOrFail($id);
        if ($u->blocked) throw new PlanException('This member is blocked — unblock them first.');
        $token = $u->createToken('impersonate-by-' . $admin->code, ['*'], Carbon::now()->addHour())->plainTextToken;
        Audit::log('admin.impersonate', $admin, 'user#' . $u->id, ['code' => $u->code]);
        return response()->json(['ok' => true, 'token' => $token, 'user' => Snapshot::user($u, true)]);
    }

    public function deposit(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $d = $request->validate(['status' => 'required|in:approved,rejected']);
        $this->wallet->processDeposit($id, $d['status']);
        Audit::log('deposit.' . $d['status'], $request->user(), 'deposit#' . $id);
        return response()->json(['ok' => true]);
    }

    /** Re-check a pending deposit on the blockchain. */
    public function recheckDeposit(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $r = $this->wallet->verifyDeposit($id);
        if ($r === null) throw new PlanException('On-chain check is not available (no API key, or the deposit is not pending).');
        return response()->json(['ok' => true] + $r);
    }

    public function withdrawal(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $d = $request->validate([
            'status' => 'required|in:approved,rejected',
            'payoutTxid' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9]+$/'],
            'note' => 'nullable|string|max:255',
        ], ['payoutTxid.regex' => 'The payout transaction hash may contain letters and digits only.']);
        if ($d['status'] === 'approved' && empty($d['payoutTxid'])) throw new PlanException('Enter the payout transaction hash (the on-chain transfer you sent) to approve.');
        $this->wallet->processWithdrawal($id, $d['status'], $d['payoutTxid'] ?? null, $d['note'] ?? null);
        Audit::log('withdrawal.' . $d['status'], $request->user(), 'withdrawal#' . $id, ['txid' => $d['payoutTxid'] ?? null, 'note' => $d['note'] ?? null]);
        Notifier::withdrawalProcessed($id);   // approved / rejected message by e-mail
        return response()->json(['ok' => true]);
    }

    /** Pending withdrawals + open tickets, with who raised them — for the admin popup that keeps reminding until each is closed. */
    public function pendingActions(Request $request): JsonResponse
    {
        $this->admin($request);
        $withdrawals = DB::table('withdrawals as w')->join('users as u', 'u.id', '=', 'w.user_id')->where('w.status', 'pending')
            ->orderBy('w.id')->get(['w.id', 'w.ref', 'w.amount', 'w.created_at', 'u.name', 'u.code']);
        $deposits = DB::table('deposits as d')->join('users as u', 'u.id', '=', 'd.user_id')->where('d.status', 'pending')
            ->orderBy('d.id')->get(['d.id', 'd.txn_id', 'd.amount', 'd.created_at', 'u.name', 'u.code']);
        $tickets = DB::table('tickets as t')->join('users as u', 'u.id', '=', 't.user_id')->where('t.status', 'open')
            ->orderBy('t.id')->get(['t.id', 't.ref', 't.subject', 't.created_at', 'u.name', 'u.code']);
        return response()->json([
            'withdrawals' => $withdrawals->map(fn ($w) => ['id' => $w->id, 'ref' => $w->ref, 'amount' => round((float) $w->amount, 2), 'name' => $w->name, 'code' => $w->code, 'date' => Snapshot::ms($w->created_at)])->values(),
            'deposits' => $deposits->map(fn ($d) => ['id' => $d->id, 'ref' => substr($d->txn_id, 0, 10) . '…', 'amount' => round((float) $d->amount, 2), 'name' => $d->name, 'code' => $d->code, 'date' => Snapshot::ms($d->created_at)])->values(),
            'tickets' => $tickets->map(fn ($t) => ['id' => $t->id, 'ref' => $t->ref, 'subject' => $t->subject, 'name' => $t->name, 'code' => $t->code, 'date' => Snapshot::ms($t->created_at)])->values(),
        ]);
    }

    public function replyTicket(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $d = $request->validate(['text' => 'required|string|max:5000']);
        if (! DB::table('tickets')->where('id', $id)->exists()) throw new PlanException('Ticket not found.');
        DB::table('ticket_replies')->insert(['ticket_id' => $id, 'by' => 'admin', 'text' => trim($d['text']), 'created_at' => Carbon::now()]);
        Audit::log('ticket.reply', $request->user(), 'ticket#' . $id);
        return response()->json(['ok' => true]);
    }

    public function closeTicket(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        DB::table('tickets')->where('id', $id)->update(['status' => 'closed']);
        return response()->json(['ok' => true]);
    }

    public function settings(Request $request): JsonResponse
    {
        $this->admin($request);
        $patch = $request->validate([
            'roiPct' => 'numeric|min:0|max:100', 'roiDays' => 'integer|min:0', 'directPct' => 'numeric|min:0|max:100', 'retopupPct' => 'numeric|min:0|max:100',
            'levelPct' => 'array|max:30', 'levelPct.*' => 'numeric|min:0|max:100', 'capNonWorking' => 'numeric|min:0', 'capWorking' => 'numeric|min:0', 'capDirectsRequired' => 'integer|min:0|max:100', 'levelUnlockPerLevel' => 'boolean', 'joinMultiple' => 'numeric|min:1', 'capMode' => 'in:business,directs', 'capBusinessMultiple' => 'numeric|min:0|max:100',
            'minJoin' => 'numeric|min:1', 'minWithdraw' => 'numeric|min:0', 'withdrawMultiple' => 'numeric|min:0', 'withdrawFeePct' => 'numeric|min:0|max:100', 'p2pFeePct' => 'numeric|min:0|max:100', 'minTransfer' => 'numeric|min:0',
            'withdrawStart' => 'integer|min:0|max:23', 'withdrawEnd' => 'integer|min:1|max:24', 'receiptHours' => 'integer|min:1|max:720',
            'tradingDays' => 'array', 'tradingDays.*' => 'integer|min:0|max:6', 'roiCreditHour' => 'integer|min:0|max:23', 'roiCreditMinute' => 'integer|min:0|max:59', 'timezone' => 'timezone', 'minDeposit' => 'numeric|min:0',
            'depositNetwork' => 'string|max:60', 'depositAddress' => ['string', 'max:120', 'regex:/^0x[0-9a-fA-F]{40}$/'],
            'emailVerifyRequired' => 'boolean', 'autoApproveDeposits' => 'boolean',
        ]);
        foreach (['levelPct', 'tradingDays'] as $k) if (isset($patch[$k])) $patch[$k] = array_values(array_map('floatval', $patch[$k]));
        if (isset($patch['tradingDays'])) $patch['tradingDays'] = array_map('intval', $patch['tradingDays']);
        $before = Settings::all();
        $after = Settings::update($patch);
        $changed = [];
        foreach ($patch as $k => $v) if (($before[$k] ?? null) != ($after[$k] ?? null)) $changed[$k] = ['from' => $before[$k] ?? null, 'to' => $after[$k] ?? null];
        if ($changed) Audit::log('settings.update', $request->user(), null, $changed);
        return response()->json(['ok' => true, 'settings' => $after]);
    }

    /** Upload your own deposit QR image (e.g. exported from your wallet app). It replaces the QR the site draws from the address. */
    public function depositQrUpload(Request $request): JsonResponse
    {
        $this->admin($request);
        $request->validate(['qr' => 'required|file|mimes:png,jpg,jpeg,webp|max:1024']);
        $f = $request->file('qr');
        $info = @getimagesize($f->getRealPath());
        if (! $info || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) return response()->json(['error' => 'That file is not a valid PNG, JPG or WEBP image.'], 422);
        if ($info[0] > 3000 || $info[1] > 3000 || $info[0] < 100 || $info[1] < 100) return response()->json(['error' => 'Image must be between 100 and 3000 pixels wide and tall.'], 422);
        $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2]];
        $dir = storage_path('app/private/branding');
        if (! is_dir($dir)) mkdir($dir, 0775, true);
        foreach (glob($dir . '/deposit-qr.*') ?: [] as $old) @unlink($old);
        $f->move($dir, 'deposit-qr.' . $ext);   // fixed name + extension from the real image type: the original file name is never used
        Settings::update(['depositQr' => $ext . ':' . time()]);
        Audit::log('settings.deposit-qr', $request->user(), null, ['action' => 'uploaded']);
        return response()->json(['ok' => true, 'settings' => Settings::all()]);
    }

    public function depositQrRemove(Request $request): JsonResponse
    {
        $this->admin($request);
        foreach (glob(storage_path('app/private/branding') . '/deposit-qr.*') ?: [] as $old) @unlink($old);
        Settings::update(['depositQr' => null]);
        Audit::log('settings.deposit-qr', $request->user(), null, ['action' => 'removed']);
        return response()->json(['ok' => true, 'settings' => Settings::all()]);
    }

    public function announce(Request $request): JsonResponse
    {
        $this->admin($request);
        $d = $request->validate(['text' => 'required|string|max:1000']);
        DB::table('announcements')->insert(['text' => trim($d['text']), 'created_at' => Carbon::now()]);
        Audit::log('announcement.post', $request->user(), null, ['text' => mb_substr(trim($d['text']), 0, 120)]);
        return response()->json(['ok' => true]);
    }

    /* ---------------- audit log ---------------- */

    public function audit(Request $request): JsonResponse
    {
        $this->admin($request);
        $q = DB::table('audit_logs')->orderByDesc('id');
        if ($a = $request->query('action')) $q->where('action', 'like', preg_replace('/[^a-z0-9._-]/i', '', $a) . '%');
        if ($s = $request->query('q')) {
            $s = '%' . addcslashes(mb_substr((string) $s, 0, 60), '%_\\') . '%';
            $q->where(fn ($w) => $w->where('actor', 'like', $s)->orWhere('target', 'like', $s)->orWhere('ip', 'like', $s));
        }
        $rows = $q->limit(min(500, max(1, (int) $request->query('limit', 200))))->get();
        return response()->json(['items' => $rows->map(fn ($r) => [
            'id' => $r->id, 'actor' => $r->actor, 'action' => $r->action, 'target' => $r->target, 'meta' => $r->meta ? json_decode($r->meta, true) : null,
            'ip' => $r->ip, 'date' => Snapshot::ms($r->created_at),
        ])->values()]);
    }

    /** Local development only: wipe and reseed the demo network. */
    public function reset(Request $request): JsonResponse
    {
        $this->admin($request);
        if (! app()->environment('local') || ! config('app.demo_mode')) abort(403, 'Reset is disabled outside local demo mode.');
        Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]);
        Settings::flush();
        return response()->json(['ok' => true]);
    }
}
