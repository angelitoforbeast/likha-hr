<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollRun extends Model
{
    use HasFactory;

    protected $fillable = [
        'cutoff_start',
        'cutoff_end',
        'created_by',
        'status',
    ];

    protected $casts = [
        'cutoff_start' => 'date',
        'cutoff_end' => 'date',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    public function isFinal(): bool
    {
        return $this->status === 'final';
    }

    /** A draft whose cutoff ended more than one cutoff (its own number of days) ago (spec 024). */
    public function isOldDraft(): bool
    {
        $days = (int) $this->cutoff_start->diffInDays($this->cutoff_end) + 1;

        return !$this->isFinal() && now()->startOfDay()->gt($this->cutoff_end->copy()->addDays($days));
    }
}
