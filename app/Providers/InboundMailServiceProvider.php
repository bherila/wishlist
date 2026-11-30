<?php

namespace App\Providers;

use App\Mail\Recipients\FollowerDirectory;
use App\Mail\Recipients\FollowerRecipientPolicy;
use App\Mail\Recipients\NoFollowers;
use App\Mail\Recipients\RecipientPolicy;
use App\Support\InboundMail\AutoReplyDetector;
use App\Support\InboundMail\Contracts\HeldReplyNotifier;
use App\Support\InboundMail\Contracts\InboundMailSource;
use App\Support\InboundMail\Contracts\ReplyHandler;
use App\Support\InboundMail\Contracts\ReplyParticipants;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\LoggingHeldReplyNotifier;
use App\Support\InboundMail\LoggingReplyHandler;
use App\Support\InboundMail\ReplyAddress;
use App\Support\InboundMail\ReplyTextExtractor;
use App\Support\InboundMail\SenderCheck;
use App\Support\InboundMail\Sources\BrevoInboundSource;
use App\Support\InboundMail\Sources\ImapSource;
use App\Support\InboundMail\Sources\NullSource;
use App\Support\InboundMail\Sources\SesInboundSource;
use App\Support\InboundMail\UserReplyParticipants;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Reply-by-email wiring. The domain overrides the defaults with `bind()` in its own
 * provider (docs/MAIL.md): ReplyHandler → PostMessage, ReplyParticipants and
 * FollowerDirectory → ListViewer-backed implementations, HeldReplyNotifier → a mail
 * with a confirm link.
 */
class InboundMailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bindIf(ReplyHandler::class, LoggingReplyHandler::class);
        $this->app->bindIf(ReplyParticipants::class, UserReplyParticipants::class);
        $this->app->bindIf(HeldReplyNotifier::class, LoggingHeldReplyNotifier::class);
        $this->app->bindIf(FollowerDirectory::class, NoFollowers::class);
        $this->app->bindIf(RecipientPolicy::class, FollowerRecipientPolicy::class);

        $this->app->bindIf(InboundMailSource::class, function (): InboundMailSource {
            /** @var array<string, mixed> $imap */
            $imap = (array) config('inbound-mail.imap', []);

            return match (config('inbound-mail.driver')) {
                'imap' => new ImapSource($imap),
                'brevo' => new BrevoInboundSource,
                'ses' => new SesInboundSource,
                default => new NullSource,
            };
        });

        $this->app->bind(ReplyTextExtractor::class, fn (): ReplyTextExtractor => new ReplyTextExtractor(
            (int) config('inbound-mail.max_reply_length', 5000),
        ));

        $this->app->bind(SenderCheck::class, function (Application $app): SenderCheck {
            $authservId = config('inbound-mail.trusted_authserv_id');

            return new SenderCheck(
                $app->make(ReplyParticipants::class),
                is_string($authservId) && trim($authservId) !== '' ? trim($authservId) : null,
            );
        });

        $this->app->bind(InboundPipeline::class, fn (Application $app): InboundPipeline => new InboundPipeline(
            $app->make(ReplyAddress::class),
            $app->make(AutoReplyDetector::class),
            $app->make(ReplyTextExtractor::class),
            $app->make(SenderCheck::class),
            $app->make(ReplyParticipants::class),
            $app->make(ReplyHandler::class),
            $app->make(HeldReplyNotifier::class),
            (int) config('inbound-mail.max_raw_bytes', 10 * 1024 * 1024),
        ));
    }
}
