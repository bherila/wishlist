<?php

namespace Tests\Support;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Testing\Fakes\MailFake;
use RuntimeException;

/** A mail fake whose provider fails once, on the first mail queued to one address. */
final class FailOnceMailFake extends MailFake
{
    private bool $failed = false;

    private function __construct(MailManager $manager, private readonly string $failFor)
    {
        parent::__construct($manager);
    }

    public static function install(string $failFor): self
    {
        $root = Mail::getFacadeRoot();
        $manager = $root instanceof MailFake ? $root->manager : $root;
        $fake = new self($manager, $failFor);
        Mail::swap($fake);

        return $fake;
    }

    /** @param  \Illuminate\Contracts\Mail\Mailable|string|array<mixed>  $view */
    public function queue($view, $queue = null)
    {
        if (! $this->failed && $view instanceof Mailable && $view->hasTo($this->failFor)) {
            $this->failed = true;
            throw new RuntimeException('mail provider unavailable');
        }

        return parent::queue($view, $queue);
    }
}
