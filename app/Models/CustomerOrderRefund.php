<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Links an Elim refund request (POST /v1/refunds) to a local customer order so the
 * customer API can ownership-check every follow-up call made by refund id.
 */
class CustomerOrderRefund extends Model
{
    protected $fillable = [
        'customer_order_id',
        'user_id',
        'elim_refund_id',
        'status',
        'request_payload',
        'last_payload',
    ];

    protected function casts(): array
    {
        return [
            'request_payload' => 'array',
            'last_payload' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(CustomerOrder::class, 'customer_order_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->customer_order_id,
            'elim_refund_id' => $this->elim_refund_id,
            'status' => $this->status,
            'elim' => $this->last_payload,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
