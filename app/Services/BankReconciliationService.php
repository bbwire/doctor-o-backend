<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\BankTransactionMatch;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class BankReconciliationService
{
    /**
     * @return array<string, mixed>
     */
    public function statement(string $from, string $to, ?int $bankAccountId = null): array
    {
        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->endOfDay();

        $receipts = WalletTopUp::query()
            ->with(['user:id,name,patient_number', 'bankMatch.bankTransaction'])
            ->where('provider', 'pesapal')
            ->where('status', 'successful')
            ->whereBetween('created_at', [$start, $end])
            ->orderBy('created_at')
            ->get();

        if ($bankAccountId) {
            $receipts = $receipts
                ->filter(function (WalletTopUp $receipt) use ($bankAccountId) {
                    $matchedBank = $receipt->bankMatch?->bankTransaction?->bank_account_id;

                    return $matchedBank === null || (int) $matchedBank === $bankAccountId;
                })
                ->values();
        }

        $periodLines = BankTransaction::query()
            ->with(['bankAccount', 'matches.walletTopUp.user:id,name,patient_number'])
            ->whereDate('transacted_on', '>=', $start->toDateString())
            ->whereDate('transacted_on', '<=', $end->toDateString())
            ->orderBy('transacted_on')
            ->orderBy('id')
            ->get();

        $bankLines = $bankAccountId
            ? $periodLines->where('bank_account_id', $bankAccountId)->values()
            : $periodLines;

        $accounts = BankAccount::query()->orderBy('name')->orderBy('id')->get()->map(function (BankAccount $account) use ($periodLines) {
            $lines = $periodLines->where('bank_account_id', $account->id);

            return [
                'id' => $account->id,
                'name' => $account->name,
                'account_number' => $account->account_number,
                'deposit_total' => round((float) $lines->sum('amount'), 2),
                'deposit_count' => $lines->count(),
            ];
        })->values()->all();

        $pesapalTotal = round((float) $receipts->sum('amount'), 2);
        $bankTotal = round((float) $bankLines->sum('amount'), 2);
        $unmatchedReceipts = $receipts->filter(fn (WalletTopUp $receipt) => $receipt->bankMatch === null);
        $unmatchedBank = $bankLines->filter(fn (BankTransaction $line) => $line->matches->isEmpty());

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'bank_account_id' => $bankAccountId,
            'bank_accounts' => $accounts,
            'summary' => [
                'pesapal_total' => $pesapalTotal,
                'pesapal_count' => $receipts->count(),
                'bank_total' => $bankTotal,
                'bank_count' => $bankLines->count(),
                'difference' => round($pesapalTotal - $bankTotal, 2),
                'unmatched_pesapal_total' => round((float) $unmatchedReceipts->sum('amount'), 2),
                'unmatched_pesapal_count' => $unmatchedReceipts->count(),
                'unmatched_bank_total' => round((float) $unmatchedBank->sum('amount'), 2),
                'unmatched_bank_count' => $unmatchedBank->count(),
            ],
            'receipts' => $receipts->map(fn (WalletTopUp $receipt) => [
                'id' => $receipt->id,
                'amount' => (float) $receipt->amount,
                'reference' => $receipt->provider_reference,
                'created_at' => $receipt->created_at?->toISOString(),
                'patient' => $receipt->user ? [
                    'name' => $receipt->user->name,
                    'patient_number' => $receipt->user->patient_number,
                ] : null,
                'bank_transaction_id' => $receipt->bankMatch?->bank_transaction_id,
            ])->values()->all(),
            'bank_transactions' => $bankLines->map(function (BankTransaction $line) {
                $matched = round((float) $line->matches->sum(fn (BankTransactionMatch $match) => (float) ($match->walletTopUp?->amount ?? 0)), 2);

                return [
                    'id' => $line->id,
                    'transacted_on' => $line->transacted_on?->toDateString(),
                    'amount' => (float) $line->amount,
                    'reference' => $line->reference,
                    'description' => $line->description,
                    'notes' => $line->notes,
                    'matched_total' => $matched,
                    'bank' => $line->bankAccount ? [
                        'id' => $line->bankAccount->id,
                        'name' => $line->bankAccount->name,
                        'account_number' => $line->bankAccount->account_number,
                    ] : null,
                    'receipts' => $line->matches->map(fn (BankTransactionMatch $match) => [
                        'id' => $match->wallet_topup_id,
                        'amount' => (float) ($match->walletTopUp?->amount ?? 0),
                        'reference' => $match->walletTopUp?->provider_reference,
                        'patient_name' => $match->walletTopUp?->user?->name,
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    public function addAccount(string $name, ?string $accountNumber, User $actor): BankAccount
    {
        $existing = BankAccount::query()
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when(
                $accountNumber,
                fn ($query) => $query->where('account_number', $accountNumber),
                fn ($query) => $query->whereNull('account_number')
            )
            ->exists();

        if ($existing) {
            throw ValidationException::withMessages([
                'name' => ['This bank is already on the list.'],
            ]);
        }

        return BankAccount::create([
            'name' => $name,
            'account_number' => $accountNumber,
            'created_by' => $actor->id,
        ]);
    }

    public function deleteAccount(BankAccount $account): void
    {
        if ($account->transactions()->exists()) {
            throw ValidationException::withMessages([
                'bank_account' => ['This bank has deposits, so it stays on the list.'],
            ]);
        }

        $account->delete();
    }

    /**
     * @param  array{bank_account_id: int, transacted_on: string, amount: float|int|string, reference?: string|null, description: string, notes?: string|null}  $data
     */
    public function addBankTransaction(array $data, User $actor): BankTransaction
    {
        $account = BankAccount::query()->findOrFail($data['bank_account_id']);
        $line = BankTransaction::create([
            'bank_account_id' => $account->id,
            'transacted_on' => $data['transacted_on'],
            'amount' => $data['amount'],
            'reference' => $data['reference'] ?? null,
            'description' => $data['description'],
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        app(AuditLogService::class)->log(
            $actor,
            'bank.recorded',
            'Recorded '.$account->name.' deposit of '.number_format((float) $line->amount, 0).' UGX',
            BankTransaction::class,
            $line->id,
            [
                'amount' => (float) $line->amount,
                'transacted_on' => $line->transacted_on?->toDateString(),
                'bank_account_id' => $account->id,
            ]
        );

        return $line;
    }

    public function deleteBankTransaction(BankTransaction $line, User $actor): void
    {
        app(AuditLogService::class)->log(
            $actor,
            'bank.removed',
            'Removed bank deposit of '.number_format((float) $line->amount, 0).' UGX',
            BankTransaction::class,
            $line->id,
            ['amount' => (float) $line->amount]
        );

        $line->delete();
    }

    public function match(BankTransaction $line, WalletTopUp $topUp): void
    {
        if ($topUp->provider !== 'pesapal' || $topUp->status !== 'successful') {
            throw ValidationException::withMessages([
                'wallet_topup_id' => ['Only a completed Pesapal receipt can be matched.'],
            ]);
        }

        $existing = BankTransactionMatch::query()->where('wallet_topup_id', $topUp->id)->first();
        if ($existing && (int) $existing->bank_transaction_id !== (int) $line->id) {
            throw ValidationException::withMessages([
                'wallet_topup_id' => ['This Pesapal receipt is already matched to a bank deposit.'],
            ]);
        }

        BankTransactionMatch::query()->updateOrCreate(
            ['wallet_topup_id' => $topUp->id],
            ['bank_transaction_id' => $line->id]
        );
    }

    public function unmatch(WalletTopUp $topUp): void
    {
        BankTransactionMatch::query()->where('wallet_topup_id', $topUp->id)->delete();
    }
}
