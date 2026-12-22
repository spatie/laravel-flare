<?php

namespace Spatie\LaravelFlare\Recorders\QueryRecorder;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Spatie\FlareClient\Enums\RecorderType;
use Spatie\FlareClient\Recorders\QueryRecorder\QueryRecorder as BaseQueryRecorder;
use Spatie\FlareClient\Spans\Span;
use Spatie\FlareClient\Support\BackTracer;
use Spatie\FlareClient\Support\Recorders;
use Spatie\FlareClient\Time\TimeHelper;
use Spatie\FlareClient\Tracer;
use Spatie\LaravelFlare\Recorders\DatabaseConnectionRecorder\DatabaseConnectionRecorder;

class QueryRecorder extends BaseQueryRecorder
{
    protected ?DatabaseConnectionRecorder $databaseConnectionRecorder = null;

    public function __construct(
        Tracer $tracer,
        BackTracer $backTracer,
        protected Dispatcher $dispatcher,
        protected Recorders $recorders,
        array $config,
    ) {
        parent::__construct($tracer, $backTracer, $config);
    }

    public function boot(): void
    {
        $this->dispatcher->listen(QueryExecuted::class, [$this, 'recordEvent']);
    }

    public function recordEvent(QueryExecuted $event): ?Span
    {
        return $this->record(
            sql: $event->sql,
            duration: $this->resolveDuration($event),
            bindings: $event->bindings,
            databaseName: $event->connection->getDatabaseName(),
            driverName: $event->connection->getDriverName(),
            attributes: [
                'laravel.db.connection' => $event->connectionName,
            ]
        );
    }

    protected function resolveDuration(QueryExecuted $event): int
    {
        $duration = TimeHelper::milliseconds($event->time);

        $databaseConnectionRecorder = $this->resolveDatabaseConnectionRecorder();

        if ($databaseConnectionRecorder === null) {
            return $duration;
        }

        $end = $this->tracer->time->getCurrentTime();

        $connectionEnd = $databaseConnectionRecorder->pullConnectionEndBetween(
            $event->connection,
            $end - $duration,
            $end,
        );

        if ($connectionEnd === null) {
            return $duration;
        }

        return $end - $connectionEnd;
    }

    protected function resolveDatabaseConnectionRecorder(): ?DatabaseConnectionRecorder
    {
        if ($this->databaseConnectionRecorder !== null) {
            return $this->databaseConnectionRecorder;
        }

        $recorder = $this->recorders->getRecorder(RecorderType::DatabaseConnection);

        if (! $recorder instanceof DatabaseConnectionRecorder) {
            return null;
        }

        return $this->databaseConnectionRecorder = $recorder;
    }
}
