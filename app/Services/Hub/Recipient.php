<?php

namespace App\Services\Hub;

/** Who a message goes to. `unsubscribeUrl` is set for announcement emails. */
class Recipient
{
    public function __construct(
        public string $email,
        public ?string $name = null,
        public ?string $phone = null,
        public ?string $unsubscribeUrl = null,
    ) {
    }
}
