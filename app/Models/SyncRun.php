<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SyncRun extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at'      => 'datetime',
            'finished_at'     => 'datetime',
            'csv_modified_at' => 'datetime',
        ];
    }

    public function issues(): HasMany
    {
        return $this->hasMany(SyncRunIssue::class);
    }

    public function durationSeconds(): ?float
    {
        if (! $this->started_at || ! $this->finished_at) {
            return null;
        }

        return round($this->started_at->diffInMilliseconds($this->finished_at) / 1000, 1);
    }
}
