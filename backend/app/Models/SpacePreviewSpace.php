<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SpacePreviewSpace extends Model
{
    protected $fillable = [
        'project_id', 'room_type', 'input_mode', 'status',
        'answers', 'original_images', 'primary_image_path',
        'primary_work_path', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'original_images' => 'array',
        ];
    }

    public function project()
    {
        return $this->belongsTo(SpacePreviewProject::class, 'project_id');
    }

    public function concepts()
    {
        return $this->hasMany(SpacePreviewConcept::class, 'space_id')->orderByDesc('version_number');
    }

    public function latestConcept()
    {
        return $this->hasOne(SpacePreviewConcept::class, 'space_id')->latestOfMany('version_number');
    }
}
