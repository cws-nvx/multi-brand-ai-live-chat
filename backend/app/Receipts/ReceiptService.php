<?php

namespace App\Receipts;

use App\Agent\ToolBox;
use App\Models\Attachment;
use Illuminate\Support\Facades\Storage;

/**
 * Reads one receipt photo for staff (P6-01…06): local reader -> our rules
 * pick amount / date / reference -> matched against the player's OWN recent
 * deposits (through the same read-only tools the assistant uses).
 *
 * The result goes to STAFF only (summary + receipt panel), never to the
 * player and never to the AI model: text inside an image can therefore not
 * instruct anything (P6-05).
 */
class ReceiptService
{
    public function __construct(private readonly ReceiptReader $reader) {}

    /**
     * @return array{attachment_id: int, status: string, fields: ?array, match: ?array, summary: string}
     */
    public function analyse(Attachment $attachment, ToolBox $tools, string $brandCurrency): array
    {
        $jpeg = Storage::disk((string) config('receipts.disk'))->get($attachment->path);
        $lines = $jpeg === null ? null : $this->reader->read($jpeg);

        if ($lines === null) {
            return [
                'attachment_id' => $attachment->id,
                'status' => Attachment::STATUS_UNAVAILABLE,
                'fields' => null,
                'match' => null,
                'summary' => 'Receipt photo sent - reading not available (please look at the image)',
            ];
        }

        $fields = ReceiptExtractor::extract($lines);
        if ($fields['status'] === 'not_receipt') {
            return [
                'attachment_id' => $attachment->id,
                'status' => Attachment::STATUS_NOT_RECEIPT,
                'fields' => $fields,
                'match' => null,
                'summary' => ReceiptMatcher::summaryLine($fields, ['text' => ''], $brandCurrency),
            ];
        }

        $deposits = $tools->call('get_recent_transactions', ['type' => 'deposit', 'limit' => 5])['transactions'] ?? [];
        $match = ReceiptMatcher::match($fields, $deposits, $brandCurrency);

        return [
            'attachment_id' => $attachment->id,
            'status' => Attachment::STATUS_READ,
            'fields' => $fields,
            'match' => $match,
            'summary' => ReceiptMatcher::summaryLine($fields, $match, $brandCurrency),
        ];
    }
}
