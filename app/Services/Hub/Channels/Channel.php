<?php

namespace App\Services\Hub\Channels;

use App\Services\Hub\HubMessage;
use App\Services\Hub\Recipient;

interface Channel
{
    public function name(): string;

    /** Whether this channel is set up and switched on. */
    public function available(): bool;

    /** Sends to one person. Returns false if it could not be sent (the reason is logged). */
    public function send(HubMessage $message, Recipient $to): bool;
}
