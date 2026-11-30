<?php

namespace App\Domain\Lists;

/** The one normalisation every address goes through before it is stored or compared. */
final class Emails
{
    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
