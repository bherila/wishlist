<?php

namespace Tests\Support\OwnerSurfaces;

use Closure;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Tests\Support\OwnerSurfaces\Sources\MessageClassSource;
use Tests\Support\RecordingPushTransport;

/**
 * Runs something with mail faked and every census member holding a push device, and returns
 * everything that reached the list's owners: each queued or sent Mailable addressed to an owner,
 * rendered, and each push payload delivered to an owner's device.
 */
final class OwnerInbox
{
    /** @return array{mail: list<string>, push: list<array<string, mixed>>} */
    public static function capture(CensusFixture $f, Closure $run): array
    {
        Mail::fake();
        $push = RecordingPushTransport::install(app(), $f->owner, $f->coOwner, $f->guest, $f->otherGuest);

        $run();

        $owners = [$f->owner->email, $f->coOwner->email];
        $mail = [];
        foreach (self::mailableClasses() as $class) {
            $toOwner = fn (Mailable $m): bool => array_filter($owners, fn (string $email): bool => $m->hasTo($email)) !== [];
            foreach ([...Mail::queued($class, $toOwner), ...Mail::sent($class, $toOwner)] as $mailable) {
                $mail[] = $mailable->render()."\n".json_encode([$mailable->subject, $mailable->buildViewData()]);
            }
        }

        return ['mail' => $mail, 'push' => [...$push->to($f->owner), ...$push->to($f->coOwner)]];
    }

    /** @return list<class-string<Mailable>> */
    private static function mailableClasses(): array
    {
        $classes = [];
        foreach ((new MessageClassSource)->discover() as $key) {
            if (str_starts_with($key, 'mail:')) {
                /** @var class-string<Mailable> $class */
                $class = substr($key, 5);
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
