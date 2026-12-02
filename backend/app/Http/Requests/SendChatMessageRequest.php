<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A chat message from a player or staff member (P2-07, P2-12).
 * - body: 1 to 2,000 characters after trimming; line breaks kept.
 * - client_message_id: optional random id from the browser, so a resend
 *   after a network hiccup never creates a duplicate.
 */
final class SendChatMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $body = $this->input('body');

        if (is_string($body)) {
            // Normalise line endings, drop invisible control characters
            // (except line breaks and tabs), trim surrounding whitespace.
            $body = str_replace(["\r\n", "\r"], "\n", $body);
            $body = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body) ?? '';
            $this->merge(['body' => trim($body)]);
        }
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'min:1', 'max:'.config('chat.max_message_length')],
            'client_message_id' => ['nullable', 'uuid'],
        ];
    }

    public function body(): string
    {
        return (string) $this->validated('body');
    }

    public function clientMessageId(): ?string
    {
        $id = $this->validated('client_message_id');

        return $id === null ? null : strtolower($id);
    }
}
