<?php

namespace App\Agent;

/**
 * Why a chat went to staff - stored as a short code, shown to staff as a
 * label (R2-07). Staff page only; the player never sees these.
 */
final class HandoffReasons
{
    public const LABELS = [
        'ai_off' => 'Automatic answers switched off',
        'wellbeing' => 'Wellbeing concern',
        'underage' => 'Possible under-age',
        'security' => 'Scam / security concern',
        'shared_secret' => 'Shared sensitive details',
        'threat' => 'Threat',
        'abuse' => 'Repeated abuse',
        'asked_for_person' => 'Asked for a person',
        'accepted_help' => 'Asked us to look into it',
        'receipt_sent' => 'Receipt photo sent',
        'money_dispute' => 'Money dispute',
        'staff_action' => 'Staff-only request',
        'account_on_hold' => 'Account on hold',
        'staff_topic' => 'Staff-only topic',
        'ai_unavailable' => 'Needs the full assistant (not available yet)',
        'model_unsure' => 'Assistant unsure',
        'model_sensitive' => 'Sensitive topic (assistant)',
        'spend_cap' => 'Spend cap reached',
        'model_error' => 'Assistant failed or too slow',
        'reply_blocked' => 'Reply blocked by the checker',
        'agent_error' => 'Internal error (handled safely)',
    ];

    public static function label(?string $reason): ?string
    {
        return $reason === null ? null : (self::LABELS[$reason] ?? $reason);
    }
}
