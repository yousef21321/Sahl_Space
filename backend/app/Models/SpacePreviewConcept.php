<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SpacePreviewConcept extends Model
{
    protected $fillable = [
        'space_id', 'version_number', 'generated_image_path', 'preview_image_path',
        'prompt_used', 'model_name', 'preset_version', 'seed',
        'neurons_estimated', 'generation_ms', 'status',
        'admin_notes', 'error_message', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
        ];
    }

    public function space()
    {
        return $this->belongsTo(SpacePreviewSpace::class, 'space_id');
    }

    public function placements()
    {
        return $this->hasMany(SpacePreviewPlacement::class, 'concept_id')->orderBy('id');
    }
}
