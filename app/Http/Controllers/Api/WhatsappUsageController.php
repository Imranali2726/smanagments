<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\WhatsappAccount;
use App\Models\WhatsappBill;
use App\Services\WhatsappBilling;
use App\Services\WhatsappQuota;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Super admin: WhatsApp messages and WhatsApp fees of every school. */
class WhatsappUsageController extends Controller
{
    /** GET /platform/whatsapp?month=2026-12 */
    public function index(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => ['nullable', 'regex:/^20\d\d-(0[1-9]|1[0-2])$/']])['month'] ?? WhatsappQuota::month();
        $counts = WhatsappBilling::counts($month);
        $bills = WhatsappBill::where('month', $month)->get()->keyBy('school_id');
        $due = WhatsappBill::whereNull('paid_at')->selectRaw('school_id, SUM(amount) as due')->groupBy('school_id')->pluck('due', 'school_id');
        $own = WhatsappAccount::withoutGlobalScopes()->get()->filter->isLive()->pluck('school_id')->flip();
        $running = $month === WhatsappQuota::month();

        $rows = School::orderBy('name')->get()->map(function (School $s) use ($month, $counts, $bills, $due, $own, $running) {
            $c = $counts[$s->id] ?? WhatsappBilling::none();
            $bill = $bills->get($s->id);

            return [
                'school' => $s->only('id', 'name', 'subdomain'),
                'enabled' => (bool) $s->wa_common, 'limit' => $s->wa_limit === null ? null : (int) $s->wa_limit,
                'own_account' => $own->has($s->id),
                'messages' => $c,
                'fee' => (float) $s->wa_fee, 'rate' => (float) $s->wa_rate,
                'so_far' => $running ? WhatsappBilling::amount($s, $month, $c['sent']) : null,   // not a bill yet
                'bill' => $bill && $bill->amount > 0 ? $bill->only('id', 'month', 'sent', 'fee', 'rate', 'amount', 'note') + ['paid_at' => $bill->paid_at?->toDateString()] : null,
                'total_due' => (float) ($due[$s->id] ?? 0),
            ];
        });

        return response()->json([
            'month' => $month, 'running' => $running, 'data' => $rows,
            'totals' => [
                'sent' => $rows->sum('messages.sent'), 'so_far' => $rows->sum('so_far'),
                'billed' => $rows->sum('bill.amount'), 'paid' => $rows->filter(fn ($r) => $r['bill']['paid_at'] ?? null)->sum('bill.amount'),
                'total_due' => $rows->sum('total_due'),
            ],
        ]);
    }

    /** GET /platform/schools/{school}/whatsapp/bills */
    public function bills(School $school): JsonResponse
    {
        return response()->json(['data' => WhatsappBill::where('school_id', $school->id)->where('amount', '>', 0)->orderByDesc('month')->get()]);
    }

    /** PUT /platform/whatsapp/bills/{bill}  { paid, amount?, note? } */
    public function update(Request $request, WhatsappBill $bill): JsonResponse
    {
        $data = $request->validate([
            'paid' => 'required|boolean',
            'amount' => 'nullable|numeric|min:0|max:100000000',
            'note' => 'nullable|string|max:255',
        ]);
        $bill->update([
            'paid_at' => $data['paid'] ? ($bill->paid_at ?? today()) : null,
            'amount' => $data['amount'] ?? $bill->amount,
            'note' => array_key_exists('note', $data) ? $data['note'] : $bill->note,
        ]);

        return response()->json(['message' => $data['paid'] ? 'Marked as paid.' : 'Marked as not paid.', 'data' => $bill]);
    }
}
