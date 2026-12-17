<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\SecurityAuthServiceProvider;
use App\Providers\SecurityHooksServiceProvider;
use App\Providers\SecurityInfraServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    HorizonServiceProvider::class,
    SecurityAuthServiceProvider::class,
    SecurityHooksServiceProvider::class,
    SecurityInfraServiceProvider::class,
];
