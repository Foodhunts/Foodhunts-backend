<?php

namespace App\Providers;

use App\Services\WhatsApp\CatalogGateway;
use App\Services\WhatsApp\ConversationEngine;
use App\Services\WhatsApp\StoreDesk;
use App\Services\WhatsApp\StoreGateway;
use App\Services\WhatsApp\SupabaseGateway;
use App\Services\WhatsApp\SupabaseStoreGateway;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The conversation engine asks for the interface, never the concrete
        // class. Without this binding the container cannot build the job and
        // every inbound WhatsApp message 500s with "CatalogGateway is not
        // instantiable" — invisible in tests, which inject a fake catalog and
        // never touch the container.
        $this->app->bind(CatalogGateway::class, SupabaseGateway::class);

        // The restaurant side of the channel. Same reasoning as below: the desk
        // and the order sweep ask for the interface, so without this binding
        // every store webhook dies with "StoreGateway is not instantiable".
        $this->app->bind(StoreGateway::class, SupabaseStoreGateway::class);

        $this->app->bind(StoreDesk::class, fn ($app) => new StoreDesk(
            $app->make(StoreGateway::class),
        ));

        // WhatsAppClient's arguments are nullable scalars, so the container
        // would happily build it with nulls and every outbound send would fail
        // silently. Feed it the real configuration.
        $this->app->bind(WhatsAppClient::class, fn () => new WhatsAppClient(
            config('whatsapp.phone_number_id'),
            config('whatsapp.access_token'),
            config('whatsapp.graph_version'),
        ));

        // Same reason: the page size default is not what the config says.
        $this->app->bind(ConversationEngine::class, fn ($app) => new ConversationEngine(
            $app->make(CatalogGateway::class),
            (int) config('whatsapp.stores_per_page', 8),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
