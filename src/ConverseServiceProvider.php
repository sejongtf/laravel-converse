<?php

declare(strict_types=1);

namespace Sejongtf\LaravelConverse;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\ConverseManager;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\SynologyChatDriver;

class ConverseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(ConverseManager::class, static function (ConverseManager $manager): void {
            $manager->extend(
                SynologyChatDriver::DRIVER,
                static fn (Application $app, array $config): SynologyChatDriver => new SynologyChatDriver($config),
            );
        });
    }
}
