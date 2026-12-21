<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Deux requêtes en même temps, chacune avec sa connexion MySQL. Les données doivent être commitées :
 * utiliser DatabaseTruncation, pas RefreshDatabase. Le test déclare une connexion `mysql_race`, copie de
 * `mysql`, d'où l'on regarde ce qui attend.
 */
trait SendsConcurrentRequests
{
    /**
     * Démarre une requête POST dans un autre processus, sans attendre sa réponse.
     *
     * @param  array<string, mixed>  $data
     */
    protected function startRequest(string $uri, string $token, array $data): Process
    {
        $database = config('database.connections.mysql');
        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/send-request.php')],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => (string) $database['host'],
                'DB_PORT' => (string) $database['port'],
                'DB_DATABASE' => (string) $database['database'],
                'DB_USERNAME' => (string) $database['username'],
                'DB_PASSWORD' => (string) $database['password'],
            ],
            json_encode(['database' => $database['database'], 'uri' => $uri, 'token' => $token, 'data' => $data], JSON_THROW_ON_ERROR),
            60,
        );
        $process->start();

        return $process;
    }

    /**
     * Rend la main quand l'autre requête est arrêtée sur un verrou, ou déjà terminée. Une lecture
     * verrouillante dure quelques millisecondes : la voir encore en cours 500 ms plus tard, c'est
     * qu'elle attend.
     */
    protected function waitUntilBlockedOrDone(Process $process): void
    {
        $waitingSince = null;
        $giveUpAt = microtime(true) + 30;

        while ($process->isRunning()) {
            if (microtime(true) > $giveUpAt) {
                throw new RuntimeException('La requête concurrente n\'a atteint aucun verrou en 30 secondes.');
            }

            $waiting = collect(DB::connection('mysql_race')->select('SHOW FULL PROCESSLIST'))
                ->contains(fn (object $thread): bool => $thread->db === config('database.connections.mysql.database')
                    && str_ends_with(rtrim((string) $thread->Info), 'for update'));
            $waitingSince = $waiting ? ($waitingSince ?? microtime(true)) : null;
            if ($waitingSince !== null && microtime(true) - $waitingSince >= 0.5) {
                return;
            }

            usleep(50_000);
        }
    }

    protected function responseOf(Process $process): TestResponse
    {
        if ($process->wait() !== 0) {
            throw new RuntimeException('Requête concurrente en échec : '.$process->getErrorOutput().$process->getOutput());
        }

        /** @var array{status: int, body: string} $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return TestResponse::fromBaseResponse(new Response($result['body'], $result['status'], ['Content-Type' => 'application/json']));
    }
}
