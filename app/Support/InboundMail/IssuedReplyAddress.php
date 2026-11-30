<?php

namespace App\Support\InboundMail;

/** A freshly issued reply address. The plain token exists only here, never in storage. */
final class IssuedReplyAddress
{
    public function __construct(
        public readonly int $tokenId,
        public readonly string $token,
        public readonly string $address,
    ) {}
}
