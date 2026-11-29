<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IdentityConflictEvidenceReview extends Model
{
    protected $table = 'portfolio_identity_conflict_evidence_reviews';

    protected $guarded = ['id'];

    public function quarantine(): BelongsTo
    {
        return $this->belongsTo(IdentityConflictQuarantine::class, 'quarantine_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    protected function casts(): array
    {
        return ['evidence_package' => 'array', 'reviewed_at' => 'datetime'];
    }
}
