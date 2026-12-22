<?php

namespace Spatie\LaravelFlare\Recorders\DatabaseConnectionRecorder;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Spatie\FlareClient\Recorders\DatabaseConnectionRecorder\DatabaseConnectionRecorder as BaseDatabaseConnectionRecorder;
use Spatie\FlareClient\Support\BackTracer;
use Spatie\FlareClient\Tracer;
use Throwable;
use WeakMap;

class DatabaseConnectionRecorder extends BaseDatabaseConnectionRecorder
{
    /** @var WeakMap<Connection, int> */
    protected WeakMap $connectionEndTimes;

    public function __construct(
        Tracer $tracer,
        BackTracer $backTracer,
        protected Dispatcher $dispatcher,
        array $config,
    ) {
        parent::__construct($tracer, $backTracer, $config);

        $this->connectionEndTimes = new WeakMap();
    }

    public function boot(): void
    {
        $this->dispatcher->listen(ConnectionEstablished::class, [$this, 'recordConnection']);
    }

    public function recordConnection(ConnectionEstablished $event): void
    {
        $this->wrapPdoResolver($event->connection, 'Pdo', 'write');
        $this->wrapPdoResolver($event->connection, 'ReadPdo', 'read');
        $this->wrapPdoResolver($event->connection, 'DirectPdo', 'direct');
    }

    protected function wrapPdoResolver(Connection $connection, string $accessor, string $role): void
    {
        $getter = "getRaw{$accessor}";
        $setter = "set{$accessor}";

        if (! method_exists($connection, $getter) || ! method_exists($connection, $setter)) {
            return;
        }

        $pdo = $connection->{$getter}();

        if (! $pdo instanceof Closure) {
            return;
        }

        $connection->{$setter}($this->traceConnection($pdo, $connection, $role));
    }

    protected function traceConnection(Closure $resolver, Connection $connection, string $role): Closure
    {
        return function () use ($resolver, $connection, $role) {
            $span = $this->recordStart(
                databaseName: $connection->getDatabaseName(),
                driverName: $connection->getDriverName(),
                attributes: [
                    'laravel.db.connection' => $connection->getName(),
                    'laravel.db.connection_role' => $role,
                ],
            );

            try {
                $pdo = $resolver();
            } catch (Throwable $exception) {
                if ($span !== null) {
                    $this->recordFailed();
                }

                throw $exception;
            }

            if ($span === null) {
                return $pdo;
            }

            $endedSpan = $this->recordEnd();

            if ($endedSpan?->end !== null) {
                $this->connectionEndTimes[$connection] = $endedSpan->end;
            }

            return $pdo;
        };
    }

    public function pullConnectionEndBetween(Connection $connection, int $start, int $end): ?int
    {
        $connectionEnd = $this->connectionEndTimes[$connection] ?? null;

        unset($this->connectionEndTimes[$connection]);

        if ($connectionEnd === null) {
            return null;
        }

        if ($connectionEnd < $start || $connectionEnd > $end) {
            return null;
        }

        return $connectionEnd;
    }
}
