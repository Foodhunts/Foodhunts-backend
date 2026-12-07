<?php
// One-off: run the WhatsApp job synchronously so we can see exactly what it
// records when Meta refuses a send. Not committed to the repo.

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$waId = $argv[1] ?? '2348145467121';

try {
    App\Jobs\ProcessWhatsAppMessage::dispatchSync($waId, 'hi');
    echo "job returned normally\n";
} catch (Throwable $e) {
    echo "job threw: ".$e->getMessage()."\n";
}
