<?php

namespace App\Services\Hub;

/**
 * One message to send through every channel that is switched on: an email
 * today, a WhatsApp message once the API is connected.
 */
class HubMessage
{
    /**
     * @param  string[]  $lines  paragraphs, plain text
     * @param  array<int, array{name: string, data: string, mime: string}>  $attachments
     */
    public function __construct(
        public string $kind,
        public string $subject,
        public string $heading,
        public array $lines = [],
        public ?string $buttonUrl = null,
        public ?string $buttonLabel = null,
        public array $details = [],      // label => value, shown as a small table (date, time, join link…)
        public array $attachments = [],
    ) {
    }

    /** Short text for WhatsApp and SMS-style channels. */
    public function shortText(): string
    {
        return trim($this->heading . "\n" . implode("\n", array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($this->details), $this->details))
            . ($this->buttonUrl ? "\n" . $this->buttonUrl : ''));
    }
}
