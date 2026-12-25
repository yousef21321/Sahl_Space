<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SpacePreviewDailyQuota extends Model
{
    protected $fillable = ['quota_date', 'neurons_used', 'neurons_limit', 'requests_count'];

    protected function casts(): array
    {
        return [
            'quota_date' => 'date',
        ];
    }
}
