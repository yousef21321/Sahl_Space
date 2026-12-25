<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SpacePreviewPlacement extends Model
{
    protected $fillable = [
        'concept_id', 'product_id', 'variant_id', 'hotspot_id',
        'x', 'y', 'w', 'h', 'transform', 'position_hint', 'source', 'verified',
        'status', 'selected', 'quantity', 'unit_price_egp',
        'previous_product_id', 'previous_position', 'changed_at',
    ];

    protected function casts(): array
    {
        return [
            'x' => 'float',
            'y' => 'float',
            'w' => 'float',
            'h' => 'float',
            'verified' => 'boolean',
            'selected' => 'boolean',
            'unit_price_egp' => 'decimal:2',
            'transform' => 'array',
            'previous_position' => 'array',
            'changed_at' => 'datetime',
        ];
    }

    public function concept()
    {
        return $this->belongsTo(SpacePreviewConcept::class, 'concept_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
