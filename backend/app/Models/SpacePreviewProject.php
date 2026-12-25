<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SpacePreviewProject extends Model
{
    protected $fillable = [
        'uuid', 'user_id', 'place_type', 'preset_version', 'custom_place_description',
        'status', 'customer_name', 'customer_phone', 'customer_notes',
        'installation_option', 'installation_price', 'installation_status',
        'governorate', 'shipping_price', 'subtotal_egp', 'total_egp',
        'deposit_paid_at', 'deposit_confirmed_by', 'deposit_source',
        'download_unlocked_at', 'download_count', 'last_downloaded_at',
        'ticket_id', 'processing_consent', 'marketing_consent',
        'regen_used', 'regen_limit', 'status_history',
        'originals_expire_at', 'previews_expire_at', 'data_expire_at',
    ];

    protected function casts(): array
    {
        return [
            'installation_price' => 'decimal:2',
            'shipping_price' => 'decimal:2',
            'subtotal_egp' => 'decimal:2',
            'total_egp' => 'decimal:2',
            'deposit_paid_at' => 'datetime',
            'download_unlocked_at' => 'datetime',
            'last_downloaded_at' => 'datetime',
            'originals_expire_at' => 'datetime',
            'previews_expire_at' => 'datetime',
            'data_expire_at' => 'datetime',
            'processing_consent' => 'boolean',
            'marketing_consent' => 'boolean',
            'status_history' => 'array',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function spaces()
    {
        return $this->hasMany(SpacePreviewSpace::class, 'project_id');
    }

    public function bomVersions()
    {
        return $this->hasMany(SpacePreviewBomVersion::class, 'project_id')->orderByDesc('version_number');
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    public function recordStatus(string $newStatus, string $reason = ''): void
    {
        $history = is_array($this->status_history) ? $this->status_history : [];
        $history[] = [
            'from' => $this->status,
            'to' => $newStatus,
            'reason' => $reason,
            'at' => now()->toIso8601String(),
        ];
        $this->status = $newStatus;
        $this->status_history = $history;
    }
}
