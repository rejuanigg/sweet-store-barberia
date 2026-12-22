<?php

namespace App\Providers;

use Cloudinary\Cloudinary;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Register the Cloudinary SDK as a single shared instance for the whole
        // request lifecycle. Doing it here (instead of `new Cloudinary(...)` inside
        // the controller) has three concrete benefits:
        //
        //   1. Credentials are read from `config('services.cloudinary')`, NOT from
        //      `env()`. Once the app runs `php artisan config:cache` (the norm in
        //      production) every `env()` call outside the config files returns null,
        //      which previously left the SDK silently unauthenticated.
        //   2. The client is built only once per request (the closure runs on the
        //      first resolution and the result is reused).
        //   3. Anything that needs `Cloudinary\Cloudinary` (the ImageService)
        //      resolves the same configured instance from the container instead of
        //      hand-rolling its own with a different config source.
        $this->app->singleton(Cloudinary::class, function () {
            $config = config('services.cloudinary');

            return new Cloudinary([
                'cloud' => [
                    'cloud_name' => $config['cloud_name'],
                    'api_key'    => $config['api_key'],
                    'api_secret' => $config['api_secret'],
                ],
                'url' => [
                    // Always generate https:// asset URLs.
                    'secure' => $config['secure'] ?? true,
                ],
            ]);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
