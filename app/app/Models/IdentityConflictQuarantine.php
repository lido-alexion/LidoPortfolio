<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IdentityConflictQuarantine extends Model
{
    protected $table = 'portfolio_identity_conflict_quarantines';

    protected $guarded = ['id'];

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }

    public function evidenceReviews(): HasMany
    {
        return $this->hasMany(IdentityConflictEvidenceReview::class, 'quarantine_id')->orderBy('id');
    }

    public function resolutionEvents(): HasMany
    {
        return $this->hasMany(IdentityConflictResolutionEvent::class, 'quarantine_id')
            ->with('resolvedBy:id,name,email')->orderBy('event_sequence');
    }

    protected function casts(): array
    {
        return ['session_date' => 'date', 'identity_evidence' => 'array', 'resolution_evidence' => 'array',
            'first_observed_at' => 'datetime', 'last_observed_at' => 'datetime', 'resolved_at' => 'datetime'];
    }
}
