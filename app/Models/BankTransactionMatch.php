<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankTransactionMatch extends Model
{
    protected $fillable = [
        'bank_transaction_id',
        'wallet_topup_id',
    ];

    public function bankTransaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class);
    }

    public function walletTopUp(): BelongsTo
    {
        return $this->belongsTo(WalletTopUp::class, 'wallet_topup_id');
    }
}
