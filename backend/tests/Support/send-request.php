<?php

declare(strict_types=1);

/*
 * Envoie une requête HTTP à l'application depuis un autre processus PHP, donc une autre connexion
 * MySQL : c'est ce qui permet à un test d'avoir deux requêtes réellement en cours en même temps.
 * Lancé par Tests\Support\SendsConcurrentRequests ; la requête arrive en JSON sur l'entrée standard.
 */

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';

/** @var array{database: string, uri: string, token: string, data: array<string, mixed>} $input */
$input = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

// Jamais une autre base que celle du test qui a lancé ce processus.
if (! $app->environment('testing') || config('database.connections.mysql.database') !== $input['database']) {
    fwrite(STDERR, 'Base de test attendue, requête non envoyée.');
    exit(1);
}

$response = $app->make(HttpKernel::class)->handle(Request::create($input['uri'], 'POST', $input['data'], server: [
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => "Bearer {$input['token']}",
]));

echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getContent()], JSON_THROW_ON_ERROR);
