<?php

namespace App\Services\Hub\Channels;

use App\Services\Hub\HubMessage;
use App\Services\Hub\Recipient;

/**
 * WhatsApp messages for the partner hub. Off until the WhatsApp Business API
 * is connected (HUB_WHATSAPP_ENABLED=true and a provider set up here).
 *
 * To connect it: send $message->shortText() (or an approved template) to
 * $to->phone through the provider's API in send(), and switch it on in .env.
 */
class WhatsAppChannel implements Channel
{
    public function name(): string
    {
        return 'whatsapp';
    }

    public function available(): bool
    {
        return (bool) config('hub.whatsapp.enabled');
    }

    public function send(HubMessage $message, Recipient $to): bool
    {
        if (! $this->available() || ! $to->phone) {
            return false;
        }

        // Not connected yet: nothing is sent.
        return false;
    }
}
