<?php

namespace App\Support\InboundMail\Contracts;

/**
 * A source the provider pushes to (a webhook) rather than one the scheduler polls.
 * `inbound-mail:poll` does nothing when the configured source is one of these.
 */
interface PushInboundSource {}
