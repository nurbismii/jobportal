<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AssessmentLink extends Model
{
    use SoftDeletes;

    public const TYPE_MCU = 'mcu';

    public function isFieldTest(): bool
    {
        return $this->assessment_type === 'lapangan' && !empty($this->field_test_config);
    }

    public function hasPublicSessionAccess(): bool
    {
        return session()->has('assessment_link_access.'.$this->id)
            && (int) session('assessment_link_pin_version.'.$this->id, 0) === (int) $this->pin_version;
    }

    public function isDocumentOnly(): bool
    {
        return $this->assessment_type === self::TYPE_MCU;
    }

    public function supportsMcuDocuments(): bool
    {
        return $this->isDocumentOnly() || $this->assessment_type === 'kesehatan';
    }

    public function getTypeLabelAttribute(): string
    {
        return $this->isDocumentOnly() ? 'Hasil MCU' : ucfirst($this->assessment_type);
    }
    protected $guarded = [];

    protected $hidden = ['pin_hash', 'pin_encrypted', 'field_test_config'];

    protected $casts = [
        'pin_encrypted' => 'encrypted',
        'form_schema' => 'array',
        'field_test_config' => 'array',
        'expires_at' => 'datetime',
        'is_active' => 'boolean',
        'deactivated_at' => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(AssessmentLinkCandidate::class);
    }

    public function isAccessibleAt(CarbonInterface $now): bool
    {
        return !$this->trashed() && $this->is_active && $this->expires_at !== null && $this->expires_at->gt($now);
    }
}
