<?php

namespace App\Domain\Lists;

enum MessageSource: string
{
    case Web = 'web';
    case Email = 'email';
    case Api = 'api';
    case System = 'system';
}
