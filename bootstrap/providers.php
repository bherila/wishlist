<?php

use App\Providers\AppServiceProvider;
use App\Providers\InboundMailServiceProvider;
use App\Providers\ListNotificationsServiceProvider;

return [
    AppServiceProvider::class,
    InboundMailServiceProvider::class,
    ListNotificationsServiceProvider::class,
];
