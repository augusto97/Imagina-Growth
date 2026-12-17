<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\SecurityAuthServiceProvider;
use App\Providers\SecurityHooksServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    HorizonServiceProvider::class,
    SecurityAuthServiceProvider::class,
    SecurityHooksServiceProvider::class,
];
