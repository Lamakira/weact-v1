<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\DeadlockRetryingRateLimiter;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

class DeadlockRetryingRateLimiterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);

        parent::tearDown();
    }

    public function test_retries_after_a_deadlock_and_returns_the_count(): void
    {
        $store = $this->store([1 => $this->deadlock()]);

        $this->assertSame(1, $this->limiter($store)->hit('cle'));
        $this->assertSame(2, $store->attempts);
    }

    public function test_rethrows_the_deadlock_after_three_attempts(): void
    {
        $last = $this->deadlock();
        $store = $this->store([1 => $this->deadlock(), 2 => $this->deadlock(), 3 => $last, 4 => $this->deadlock()]);

        $this->assertSame($last, $this->thrownByHit($store));
        $this->assertSame(3, $store->attempts);
    }

    public function test_does_not_retry_another_database_error(): void
    {
        $error = $this->queryException('SQLSTATE[42S02]: Base table or view not found');
        $store = $this->store([1 => $error]);

        $this->assertSame($error, $this->thrownByHit($store));
        $this->assertSame(1, $store->attempts);
    }

    public function test_does_not_retry_a_non_database_exception(): void
    {
        $error = new RuntimeException('Deadlock found when trying to get lock');
        $store = $this->store([1 => $error]);

        $this->assertSame($error, $this->thrownByHit($store));
        $this->assertSame(1, $store->attempts);
    }

    private function limiter(ArrayStore $store): DeadlockRetryingRateLimiter
    {
        return new DeadlockRetryingRateLimiter(new Repository($store));
    }

    private function thrownByHit(ArrayStore $store): ?Throwable
    {
        try {
            $this->limiter($store)->hit('cle');
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    private function deadlock(): QueryException
    {
        return $this->queryException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
    }

    private function queryException(string $message): QueryException
    {
        return new QueryException('mysql', 'insert ignore into `cache` ...', [], new \PDOException($message));
    }

    /**
     * Magasin en mémoire dont `add()` lève l'exception prévue pour un numéro d'appel donné.
     * Une tentative appelle `add()` sur la clé `:timer` puis sur le compteur : on compte
     * les tentatives sur la clé `:timer`, appelée exactement une fois par tentative.
     *
     * @param  array<int, Throwable>  $throwsOnCall
     */
    private function store(array $throwsOnCall): ArrayStore
    {
        return new class($throwsOnCall) extends ArrayStore
        {
            public int $attempts = 0;

            private int $calls = 0;

            /** @param  array<int, Throwable>  $throwsOnCall */
            public function __construct(private array $throwsOnCall)
            {
                parent::__construct();
            }

            public function add($key, $value, $seconds)
            {
                $this->attempts += str_ends_with($key, ':timer') ? 1 : 0;

                if (isset($this->throwsOnCall[++$this->calls])) {
                    throw $this->throwsOnCall[$this->calls];
                }

                return $this->get($key) === null && $this->put($key, $value, $seconds);
            }
        };
    }
}
