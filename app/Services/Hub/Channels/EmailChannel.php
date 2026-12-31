<?php

namespace App\Services\Hub\Channels;

use App\Mail\HubMail;
use App\Services\Hub\HubMessage;
use App\Services\Hub\Recipient;
use Illuminate\Support\Facades\Mail;

class EmailChannel implements Channel
{
    public function name(): string
    {
        return 'email';
    }

    public function available(): bool
    {
        return true;
    }

    public function send(HubMessage $message, Recipient $to): bool
    {
        if (! filter_var($to->email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        try {
            Mail::to($to->email, $to->name)->send(new HubMail($message, $to));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
