<?php

// Laravel 12 loads application providers from this file. It was missing from
// the repository, so App\Providers\AppServiceProvider was never registered and
// none of its bindings ran — every inbound WhatsApp message died with
// "CatalogGateway is not instantiable" no matter what the provider contained.
return [
    App\Providers\AppServiceProvider::class,
];
