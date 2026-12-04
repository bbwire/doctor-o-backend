<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\PayoutRequest;
use App\Models\WalletTopUp;
use App\Services\AdminFinanceService;
use App\Services\BankReconciliationService;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinanceController extends Controller
{
    public function __construct(
        private readonly AdminFinanceService $financeService,
        private readonly SettingsService $settingsService,
        private readonly BankReconciliationService $reconciliation
    ) {}

    /**
     * Finance overview: summary, platform revenue %, and trend data for charts.
     */
    public function index(Request $request): JsonResponse
    {
        $from = $request->get('from');
        $to = $request->get('to');
        $days = max(7, min(90, (int) $request->get('days', 30)));

        $summary = $this->financeService->summary($from ?: null, $to ?: null);
        $trends = $this->financeService->trends($days);
        $platformRevenuePercentage = $this->settingsService->getPlatformRevenuePercentage();

        return response()->json([
            'data' => [
                'summary' => $summary,
                'trends' => $trends,
                'platform_revenue_percentage' => $platformRevenuePercentage,
            ],
        ]);
    }

    /**
     * Patient credit purchases (top-ups) paginated list.
     */
    public function topUps(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->get('per_page', 15)));
        $from = $request->get('from') ?: null;
        $to = $request->get('to') ?: null;

        $paginator = $this->financeService->topUpsList($perPage, $from, $to);
        $data = $paginator->getCollection()->map(fn ($t) => [
            'id' => $t->id,
            'user_id' => $t->user_id,
            'user' => $t->user ? ['id' => $t->user->id, 'name' => $t->user->name, 'email' => $t->user->email, 'patient_number' => $t->user->patient_number] : null,
            'amount' => (float) $t->amount,
            'created_at' => $t->created_at->toISOString(),
        ])->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Consultation fees / settlements paginated list.
     */
    public function settlements(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->get('per_page', 15)));
        $from = $request->get('from') ?: null;
        $to = $request->get('to') ?: null;

        $paginator = $this->financeService->settlementsList($perPage, $from, $to);
        $data = $paginator->getCollection()->map(fn ($s) => [
            'id' => $s->id,
            'invoice_number' => $s->invoice_number,
            'consultation_id' => $s->consultation_id,
            'consultation_number' => $s->consultation?->consultation_number,
            'consultation_type' => $s->consultation?->consultation_type,
            'scheduled_at' => $s->consultation?->scheduled_at?->toISOString(),
            'patient' => $s->patient ? ['id' => $s->patient->id, 'name' => $s->patient->name, 'email' => $s->patient->email, 'patient_number' => $s->patient->patient_number] : null,
            'doctor' => $s->doctor ? ['id' => $s->doctor->id, 'name' => $s->doctor->name, 'email' => $s->doctor->email] : null,
            'amount_paid' => (float) $s->amount_paid,
            'platform_fee_percentage' => (float) $s->platform_fee_percentage,
            'platform_fee' => (float) $s->platform_fee,
            'doctor_earning' => (float) $s->doctor_earning,
            'created_at' => $s->created_at->toISOString(),
        ])->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Consultation revenue details with filtering.
     */
    public function consultationRevenue(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->get('per_page', 15)));
        $page = (int) $request->get('page', 1);
        $period = $request->get('period');
        $type = $request->get('type');
        $doctorId = $request->get('doctor_id');

        $result = $this->financeService->consultationRevenue($perPage, $page, $period, $type, $doctorId);
        $data = $result['data']->map(fn ($item) => [
            'id' => $item->id,
            'created_at' => $item->created_at?->toISOString(),
            'invoice_number' => $item->invoice_number,
            'consultation_id' => $item->consultation_id,
            'consultation_number' => $item->consultation?->consultation_number,
            'doctor_id' => $item->doctor_id,
            'patient' => $item->patient ? ['id' => $item->patient->id, 'name' => $item->patient->name, 'email' => $item->patient->email, 'patient_number' => $item->patient->patient_number] : null,
            'doctor' => $item->doctor ? ['id' => $item->doctor->id, 'name' => $item->doctor->name] : null,
            'consultation_type' => $item->consultation?->consultation_type ?? 'Unknown',
            'amount_paid' => (float) $item->amount_paid,
            'platform_fee' => (float) $item->platform_fee,
            'doctor_earning' => (float) $item->doctor_earning,
        ])->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $result['total'],
            ],
            'summary' => $result['summary'],
        ]);
    }

    /**
     * Platform revenue details with trends.
     */
    public function platformRevenue(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->get('per_page', 15)));
        $page = (int) $request->get('page', 1);
        $days = max(7, min(90, (int) $request->get('days', 30)));

        $result = $this->financeService->platformRevenue($perPage, $page, $days);
        $data = $result['data']->map(fn ($item) => [
            'id' => $item->id,
            'created_at' => $item->created_at?->toISOString(),
            'consultation_id' => $item->consultation_id ? '#' . $item->consultation_id : '–',
            'patient' => $item->patient ? ['id' => $item->patient->id, 'name' => $item->patient->name, 'email' => $item->patient->email, 'patient_number' => $item->patient->patient_number] : null,
            'doctor' => $item->doctor ? ['id' => $item->doctor->id, 'name' => $item->doctor->name] : null,
            'source' => $item->source ?? 'Consultation Fee',
            'amount' => (float) $item->amount,
            'rate' => $item->rate ?? $this->settingsService->getPlatformRevenuePercentage(),
            'status' => $item->status ?? 'completed',
        ])->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $result['total'],
            ],
            'summary' => $result['summary'],
        ]);
    }

    /**
     * Doctor earnings details with filtering.
     */
    public function doctorEarnings(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->get('per_page', 15)));
        $page = (int) $request->get('page', 1);
        $period = $request->get('period');
        $speciality = $request->get('speciality');
        $doctorId = $request->get('doctor_id');

        $result = $this->financeService->doctorEarnings($perPage, $page, $period, $speciality, $doctorId);
        $paginator = $result['data'];
        $data = $paginator->getCollection()->map(fn ($item) => [
            'id' => $item->id,
            'created_at' => $item->created_at?->toISOString(),
            'doctor' => $item->doctor ? ['id' => $item->doctor->id, 'name' => $item->doctor->name, 'speciality' => $item->doctor->speciality] : null,
            'speciality' => $item->doctor?->speciality ?? 'Unknown',
            'consultation_count' => 1,
            'total_earnings' => (float) $item->doctor_earning,
            'platform_fees' => (float) $item->platform_fees,
            'net_earnings' => (float) $item->doctor_earning,
            'payout_status' => 'pending', // Default status since column doesn't exist
        ])->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $result['total'],
            ],
            'summary' => $result['summary'],
        ]);
    }

    /**
     * Institution revenue details with trends.
     */
    public function institutionRevenue(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->get('per_page', 15)));
        $page = (int) $request->get('page', 1);
        $days = max(7, min(90, (int) $request->get('days', 30)));
        $from = $request->get('from') ?: null;
        $to = $request->get('to') ?: null;

        $paginator = $this->financeService->institutionPaymentsList($perPage, $from, $to);
        $data = $paginator->getCollection()->map(fn ($item) => [
            'id' => $item->id,
            'created_at' => $item->created_at?->toISOString(),
            'institution' => $item->institution ? ['id' => $item->institution->id, 'name' => $item->institution->name] : null,
            'amount' => (float) $item->amount,
            'type' => $item->type ?? 'subscription',
            'description' => $item->description,
        ])->all();

        $summary = $this->financeService->summary($from, $to);
        $trends = $this->financeService->trends($days);
        $thisMonth = $this->financeService->summary(
            now()->startOfMonth()->toDateTimeString(),
            now()->endOfMonth()->toDateTimeString()
        );

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => [
                'total_revenue' => $summary['total_institution_revenue'],
                'this_month' => $thisMonth['total_institution_revenue'],
            ],
            'trends' => $trends['institution_revenue'] ?? ['dates' => [], 'values' => []],
        ]);
    }

    /**
     * Doctor payment requests waiting for an accountant to approve or decline.
     */
    public function payoutRequests(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $allowed = ['pending', 'approved', 'rejected', 'paid'];
        if (! is_string($status) || ! in_array($status, $allowed, true)) {
            $status = null;
        }

        $perPage = max(1, min(50, (int) $request->query('per_page', 20)));
        $page = $this->financeService->paginatePayouts($status, $perPage);

        return response()->json([
            'data' => $page->getCollection()->map(fn (PayoutRequest $payout) => $this->payoutPayload($payout))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function approvePayout(Request $request, PayoutRequest $payoutRequest): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $payout = $this->financeService->approvePayout($payoutRequest, $request->user(), $validated['notes'] ?? null);

        return response()->json([
            'data' => $this->payoutPayload($payout),
        ]);
    }

    public function rejectPayout(Request $request, PayoutRequest $payoutRequest): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $payout = $this->financeService->rejectPayout($payoutRequest, $request->user(), $validated['notes'] ?? null);

        return response()->json([
            'data' => $this->payoutPayload($payout),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payoutPayload(PayoutRequest $payout): array
    {
        return [
            'id' => $payout->id,
            'amount' => (float) $payout->amount,
            'status' => $payout->status,
            'notes' => $payout->notes,
            'requested_at' => $payout->requested_at?->toISOString(),
            'processed_at' => $payout->processed_at?->toISOString(),
            'doctor' => $payout->user ? [
                'id' => $payout->user->id,
                'name' => $payout->user->name,
                'email' => $payout->user->email,
            ] : null,
        ];
    }

    public function reconciliation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
        ]);

        return response()->json([
            'data' => $this->reconciliation->statement(
                $validated['from'],
                $validated['to'],
                isset($validated['bank_account_id']) ? (int) $validated['bank_account_id'] : null
            ),
        ]);
    }

    public function storeBankAccount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:40'],
        ]);

        $accountNumber = $validated['account_number'] ?? null;
        $accountNumber = is_string($accountNumber) ? trim($accountNumber) : '';

        $account = $this->reconciliation->addAccount(
            trim($validated['name']),
            $accountNumber !== '' ? $accountNumber : null,
            $request->user()
        );

        return response()->json([
            'data' => [
                'id' => $account->id,
                'name' => $account->name,
                'account_number' => $account->account_number,
            ],
        ], 201);
    }

    public function destroyBankAccount(BankAccount $bankAccount): JsonResponse
    {
        $this->reconciliation->deleteAccount($bankAccount);

        return response()->json(['message' => 'Bank removed.']);
    }

    public function storeBankTransaction(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'transacted_on' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:1'],
            'reference' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $line = $this->reconciliation->addBankTransaction($validated, $request->user());

        return response()->json([
            'data' => [
                'id' => $line->id,
                'amount' => (float) $line->amount,
                'transacted_on' => $line->transacted_on?->toDateString(),
            ],
        ], 201);
    }

    public function destroyBankTransaction(Request $request, BankTransaction $bankTransaction): JsonResponse
    {
        $this->reconciliation->deleteBankTransaction($bankTransaction, $request->user());

        return response()->json(['message' => 'Bank deposit removed.']);
    }

    public function matchBankTransaction(Request $request, BankTransaction $bankTransaction): JsonResponse
    {
        $validated = $request->validate([
            'wallet_topup_id' => ['required', 'integer', 'exists:wallet_topups,id'],
        ]);

        $topUp = WalletTopUp::query()->findOrFail($validated['wallet_topup_id']);
        $this->reconciliation->match($bankTransaction, $topUp);

        return response()->json(['message' => 'Pesapal receipt matched to the bank deposit.']);
    }

    public function unmatchReceipt(WalletTopUp $walletTopUp): JsonResponse
    {
        $this->reconciliation->unmatch($walletTopUp);

        return response()->json(['message' => 'Match cleared.']);
    }

    /**
     * Process doctor payouts.
     */
    public function processPayouts(Request $request): JsonResponse
    {
        try {
            $this->financeService->processPayouts();
            
            return response()->json([
                'success' => true,
                'message' => 'Doctor payouts processed successfully.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to process payouts: ' . $e->getMessage(),
            ], 500);
        }
    }
}
