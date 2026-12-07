<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One chat message. Append-only: the app never edits or deletes messages, so
 * the record of who said what (sender_type + sender_user_id) stays reliable.
 */
#[Fillable(['conversation_id', 'sender_type', 'sender_user_id', 'kind', 'body', 'client_message_id', 'created_at'])]
class Message extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const FROM_USER = 'user';

    public const FROM_STAFF = 'staff';

    public const FROM_AI = 'ai';

    /** Message kinds (database CHECK): normal text, holding line, reassurance while waiting, fixed reply. */
    public const KIND_TEXT = 'text';

    public const KIND_HOLDING = 'holding';

    public const KIND_REASSURANCE = 'reassurance';

    public const KIND_FIXED = 'fixed_reply';

    /** Phase 6: a player's receipt photo (the file is an Attachment; body is a short label). */
    public const KIND_IMAGE = 'image';

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Messages are append-only and cannot be edited.'));
        static::deleting(fn () => throw new LogicException('Messages are append-only and cannot be deleted.'));
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }
}
