<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IdentityConflictResolutionEvent extends Model
{
    public $timestamps = false;

    protected $table = 'portfolio_identity_conflict_resolution_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['resolution_evidence' => 'array', 'resolved_at' => 'datetime'];
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
