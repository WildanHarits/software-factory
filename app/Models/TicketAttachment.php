<?php

namespace App\Models;

use Database\Factories\TicketAttachmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A supporting file on a ticket (a mockup, a PDF brief, sample data). The agent gets a copy
 * in its workspace on every run; it is never committed to the repository.
 *
 * @property int $id
 * @property int $ticket_id
 * @property int|null $uploaded_by
 * @property string $name
 * @property string $path
 * @property string|null $mime_type
 * @property int $size
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Ticket $ticket
 * @property-read User|null $uploader
 */
#[Fillable(['ticket_id', 'uploaded_by', 'name', 'path', 'mime_type', 'size'])]
class TicketAttachment extends Model
{
    /** @use HasFactory<TicketAttachmentFactory> */
    use HasFactory;

    /** Files are kept on the private "local" disk (storage/app/private). */
    public const DISK = 'local';

    protected static function booted(): void
    {
        // Deleting the row (directly, or when its ticket is removed for good) deletes the file.
        static::deleted(function (TicketAttachment $attachment) {
            Storage::disk(self::DISK)->delete($attachment->path);
        });
    }

    /**
     * @return BelongsTo<Ticket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime_type, 'image/');
    }

    /**
     * @return array<string, mixed>
     */
    public function toSummary(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'mime_type' => $this->mime_type,
            'size' => $this->size,
            'is_image' => $this->isImage(),
            'uploaded_by' => $this->uploader?->name,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
