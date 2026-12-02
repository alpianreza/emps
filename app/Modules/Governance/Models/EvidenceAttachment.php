<?php

namespace App\Modules\Governance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Storage;
use LogicException;

class EvidenceAttachment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'attachable_type',
        'attachable_id',
        'file_path',
        'original_filename',
        'mime_type',
        'file_size',
        'sha256_hash',
        'uploaded_by',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Bukti lampiran SHA-256 (evidence_attachments) bersifat immutable dan tidak dapat diubah.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Bukti lampiran SHA-256 (evidence_attachments) bersifat immutable dan tidak dapat dihapus.');
        });
    }

    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function verifyFileIntegrity(): bool
    {
        if (! Storage::disk('local')->exists($this->file_path)) {
            return false;
        }

        $absolutePath = Storage::disk('local')->path($this->file_path);
        $actualHash = hash_file('sha256', $absolutePath);

        return is_string($actualHash) && hash_equals($this->sha256_hash, $actualHash);
    }

    public function humanFileSize(): string
    {
        if ($this->file_size < 1024) {
            return $this->file_size.' B';
        }
        if ($this->file_size < 1048576) {
            return number_format($this->file_size / 1024, 1).' KB';
        }

        return number_format($this->file_size / 1048576, 2).' MB';
    }
}
