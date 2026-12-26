<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What one school owes AAS for one month on the common WhatsApp number. Not tenant-scoped: only the super admin uses it. */
class WhatsappBill extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sent' => 'integer', 'fee' => 'float', 'rate' => 'float', 'amount' => 'float', 'paid_at' => 'date:Y-m-d'];
    }
}
