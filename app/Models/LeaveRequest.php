<?php

namespace App\Models;

use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use Database\Factories\LeaveRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class LeaveRequest extends Model
{
    /** @use HasFactory<LeaveRequestFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'type',
        'start_date',
        'end_date',
        'reason',
        'attachment_path',
        'status',
        'reviewed_by',
        'reviewed_at',
        'review_note',
    ];

    protected function casts(): array
    {
        return [
            'type' => LeaveType::class,
            'start_date' => 'date',
            'end_date' => 'date',
            'status' => LeaveStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    /**
     * Pengajuan yang rentangnya beririsan dengan rentang tertentu.
     */
    public function scopeOverlapping(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString());
    }

    public function scopeWithStatus(Builder $query, LeaveStatus ...$statuses): Builder
    {
        return $query->whereIn('status', array_map(fn (LeaveStatus $status): string => $status->value, $statuses));
    }

    public function coversDate(Carbon $date): bool
    {
        return $this->start_date->lte($date) && $this->end_date->gte($date);
    }

    public function isPending(): bool
    {
        return $this->status === LeaveStatus::Pending;
    }

    public function isApproved(): bool
    {
        return $this->status === LeaveStatus::Approved;
    }

    /**
     * Validasi path lampiran agar selalu berada di dalam direktori `leave-attachments/`
     * tanpa path traversal.
     */
    public function validatedAttachmentPath(): ?string
    {
        $path = str_replace('\\', '/', trim((string) $this->attachment_path));
        if ($path === '' || str_contains($path, '..') || ! str_starts_with($path, 'leave-attachments/')) {
            return null;
        }

        return $path;
    }

    /**
     * Nama file aman untuk tampilan UI maupun header Content-Disposition.
     */
    public function safeAttachmentFilename(?string $mime = null): string
    {
        $ext = match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => strtolower((string) pathinfo((string) $this->attachment_path, PATHINFO_EXTENSION)),
        };

        $ext = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true) ? $ext : 'bin';
        $type = preg_replace('/[^a-z0-9_-]/i', '-', $this->type->value) ?: 'cuti';
        $date = $this->start_date?->toDateString() ?? 'tanggal';

        return "lampiran-{$type}-{$date}.{$ext}";
    }
}
