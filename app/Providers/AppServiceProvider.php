<?php

namespace App\Providers;

use App\Exceptions\GoogleDriveAuthenticationException;
use App\Models\Transaction;
use App\Services\SheetSyncChanges;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Storage;
use Masbug\Flysystem\GoogleDriveAdapter;
use Google\Client as GoogleClient;
use Google\Service\Drive as GoogleDrive;
use League\Flysystem\Filesystem;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\Gate::define('admin', function ($user) {
            return $user->role === 'admin';
        });

        \Illuminate\Support\Facades\Gate::define('supervisor', function ($user) {
            return $user->role === 'supervisor';
        });

        \Illuminate\Support\Facades\Gate::define('developer', function ($user) {
            return $user->role === 'developer';
        });

        Transaction::saved([SheetSyncChanges::class, 'mark']);
        Transaction::deleted([SheetSyncChanges::class, 'mark']);

        Storage::extend('google', function ($app, $config) {
            if (empty($config['clientId']) || empty($config['clientSecret']) || empty($config['refreshToken'])) {
                throw new GoogleDriveAuthenticationException;
            }

            $client = new GoogleClient();
            $client->setClientId($config['clientId']);
            $client->setClientSecret($config['clientSecret']);
            $token = $client->fetchAccessTokenWithRefreshToken($config['refreshToken']);
            if (empty($token['access_token'])) {
                throw new GoogleDriveAuthenticationException;
            }

            $service = new GoogleDrive($client);
            $adapter = new GoogleDriveAdapter($service, $config['folderId'] ?? '/');

            return new \Illuminate\Filesystem\FilesystemAdapter(
                new Filesystem($adapter), $adapter, ['throw' => true]
            );
        });
    }
}
