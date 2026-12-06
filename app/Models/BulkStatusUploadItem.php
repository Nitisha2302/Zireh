<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BulkStatusUploadItem extends Model
{
    public $timestamps = false;

    public const OUTCOME_UPDATED = 'updated';

    public const OUTCOME_SKIPPED = 'skipped';

    public const OUTCOME_DUPLICATE = 'duplicate';

    public const OUTCOME_NOT_FOUND = 'not_found';

    public const OUTCOME_ERROR = 'error';

    protected $fillable = [
        'bulk_status_upload_id',
        'row_number',
        'raw_code',
        'normalized_code',
        'customer_order_id',
        'matched_by',
        'from_status',
        'to_status',
        'outcome',
        'message',
        'push_sent',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
            'push_sent' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function upload(): BelongsTo
    {
        return $this->belongsTo(BulkStatusUpload::class, 'bulk_status_upload_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(CustomerOrder::class, 'customer_order_id');
    }

    public function fromOrderStatus(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class, 'from_status', 'code');
    }

    public function toOrderStatus(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class, 'to_status', 'code');
    }

    public function outcomeBadgeClass(): string
    {
        return match ($this->outcome) {
            self::OUTCOME_UPDATED => 'bg-label-success',
            self::OUTCOME_SKIPPED => 'bg-label-info',
            self::OUTCOME_DUPLICATE => 'bg-label-warning',
            self::OUTCOME_NOT_FOUND => 'bg-label-secondary',
            default => 'bg-label-danger',
        };
    }
}
