<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A player's uploaded receipt photo (phase 6). The file is the cleaned copy
 * on the PRIVATE disk; `path` is never sent to a browser (files are served
 * only through the access-checked endpoints).
 *
 * Only the reading may be filled in later; everything else is fixed, and
 * rows are never deleted by the app (same as messages).
 */
#[Fillable(['conversation_id', 'message_id', 'uploader_user_id', 'kind', 'path', 'mime', 'width', 'height', 'bytes', 'sha256', 'reading_status', 'reading', 'read_at'])]
#[Hidden(['path'])]
class Attachment extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const STATUS_PENDING = 'pending';

    public const STATUS_READ = 'read';

    public const STATUS_NOT_RECEIPT = 'not_receipt';

    public const STATUS_UNAVAILABLE = 'unavailable';

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'bytes' => 'integer',
            'reading' => 'array',
            'read_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Attachment $a) {
            $changed = array_keys($a->getDirty());
            if (array_diff($changed, ['reading_status', 'reading', 'read_at']) !== []) {
                throw new LogicException('Only the reading of an attachment can change.');
            }
        });
        static::deleting(fn () => throw new LogicException('Attachments are kept like messages.'));
    }
}
