<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SpacePreviewBomVersion extends Model
{
    protected $fillable = [
        'project_id', 'version_number', 'items_snapshot',
        'subtotal_egp', 'installation_option', 'installation_price',
        'shipping_price', 'total_egp', 'reason', 'locked_by_deposit',
    ];

    protected function casts(): array
    {
        return [
            'items_snapshot' => 'array',
            'subtotal_egp' => 'decimal:2',
            'installation_price' => 'decimal:2',
            'shipping_price' => 'decimal:2',
            'total_egp' => 'decimal:2',
            'locked_by_deposit' => 'boolean',
        ];
    }
}
