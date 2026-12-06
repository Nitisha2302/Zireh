<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BulkStatusUpload extends Model
{
    public const PANEL_ADMIN = 'admin';

    public const PANEL_CHINA = 'china';

    public const PANEL_TAJIKISTAN = 'tajikistan';

    protected $fillable = [
        'admin_id',
        'panel',
        'target_status_code',
        'original_filename',
        'selected_column',
        'has_header',
        'notes',
        'total_rows_count',
        'unique_codes_count',
        'matched_count',
        'updated_count',
        'skipped_count',
        'duplicate_count',
        'not_found_count',
        'error_count',
        'push_sent_count',
    ];

    protected function casts(): array
    {
        return [
            'has_header' => 'boolean',
            'total_rows_count' => 'integer',
            'unique_codes_count' => 'integer',
            'matched_count' => 'integer',
            'updated_count' => 'integer',
            'skipped_count' => 'integer',
            'duplicate_count' => 'integer',
            'not_found_count' => 'integer',
            'error_count' => 'integer',
            'push_sent_count' => 'integer',
        ];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'admin_id');
    }

    public function targetOrderStatus(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class, 'target_status_code', 'code');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BulkStatusUploadItem::class, 'bulk_status_upload_id');
    }

    public function panelLabel(): string
    {
        return match ($this->panel) {
            self::PANEL_CHINA => __('admin.china_warehouse_panel'),
            self::PANEL_TAJIKISTAN => __('admin.tajikistan_warehouse_panel'),
            default => __('admin.admin_panel'),
        };
    }
}
