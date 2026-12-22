<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobInterrupted;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Schema;
use Spatie\FlareClient\Enums\LifecycleStage;
use Spatie\FlareClient\Enums\SpanEventType;
use Spatie\FlareClient\Enums\SpanStatusCode;
use Spatie\FlareClient\Enums\SpanType;
use Spatie\FlareClient\Flare;
use Spatie\FlareClient\FlareConfig;
use Spatie\FlareClient\Sampling\SamplingRule as BaseSamplingRule;
use Spatie\FlareClient\Support\Ids;
use Spatie\FlareClient\Support\Lifecycle;
use Spatie\FlareClient\Tests\Shared\FakeApi;
use Spatie\FlareClient\Tests\Shared\FakeIds;
use Spatie\LaravelFlare\Recorders\JobRecorder\JobRecorder;
use Spatie\LaravelFlare\Sampling\SamplingRule;
use Spatie\LaravelFlare\Tests\stubs\Jobs\SerializesModelsJob;
use Workbench\App\Models\Post;

it('can trace jobs executions', function () {
    $flare = setupFlare(alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    try {
        dispatch(function () {
            return 'ok';
        })->onConnection('sync');
    } catch (Exception $e) {
        $this->assertNotNull($e);
    }

    $flare->tracer->endTrace();

    FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(0)
        ->expectType(SpanType::Job)
        ->expectName('Job - Closure (JobRecorderTest.php:'.__LINE__ - 13 .')')
        ->expectAttribute('laravel.job.queue.connection_name', 'sync')
        ->expectAttribute('laravel.job.queue.name', 'sync')
        ->expectAttribute('laravel.job.success', true)
        ->expectHasAttribute('flare.peak_memory_usage')
        ->expectSpanEventCount(0);
});

it('can trace jobs failures', function () {
    $flare = setupFlare(alwaysSampleTraces: true, isUsingSubtasks: true);

    $flare->tracer->startTrace();

    try {
        dispatch(function () {
            throw new \Exception('Failed');
        })->onConnection('sync');
    } catch (\Exception $e) {
        $this->assertNotNull($e);
    }

    $flare->tracer->endTrace();

    FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(0)
        ->expectType(SpanType::Job)
        ->expectAttribute('laravel.job.success', false)
        ->expectSpanEventCount(1)
        ->expectSpanEvent(0)
        ->expectName('Exception - Exception')
        ->expectType(SpanEventType::Exception)
        ->expectAttribute('exception.message', 'Failed');
});

it('can trace and at the same time report job exceptions', function () {
    FakeIds::setup()->nextUuid('fake-uuid');

    $flare = setupFlare(alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    dispatch(function () {
        app(Flare::class)->reportHandled(new \Exception('Failed'));
    })->onConnection('sync');

    $flare->tracer->endTrace();

    FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(0)
        ->expectSpanEvent(0)
        ->expectAttribute('exception.id', 'fake-uuid');

    FakeApi::lastReport()->expectTrackingUuid('fake-uuid');
});

it('lets a queue sampling rule decide per job instead of inheriting the dispatcher decision', function (BaseSamplingRule $rule) {
    FakeIds::setup()->nextTraceId('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');

    $flare = setupFlare(fn (FlareConfig $config) => $config->trace(true)->sampleTracesDynamic(
        baseRate: 0,
        rules: [$rule],
    ), isUsingSubtasks: true);

    $job = new SyncJob(app(), json_encode([
        'displayName' => 'App\\Jobs\\SendNewsletter',
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'data' => ['commandName' => 'App\\Jobs\\SendNewsletter', 'command' => ''],
        Ids::FLARE_TRACE_PARENT => '00-1234567890abcdef1234567890abcdef-fedcba9876543210-00',
    ]), 'redis', 'sync');

    $span = app(JobRecorder::class)->recordProcessing(new JobProcessing('redis', $job));

    expect($flare->tracer->isSampling())->toBeTrue();
    expect($span->traceId)->toBe('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
})->with([
    'queue name' => fn () => SamplingRule::forQueueName('sync', 1.0),
    'queue connection' => fn () => SamplingRule::forQueueConnection('redis', 1.0),
]);

it('ends the job span as a failure when the job times out', function () {
    $flare = setupFlare(alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    $job = fakeSyncJob();

    $recorder = app(JobRecorder::class);
    $recorder->recordProcessing(new JobProcessing('redis', $job));
    $recorder->recordTimedOut(new JobTimedOut('redis', $job, 60));

    $flare->tracer->endTrace();

    $span = FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(0)
        ->expectType(SpanType::Job)
        ->expectEnded()
        ->expectAttribute('laravel.job.success', false)
        ->expectAttribute('laravel.job.timed_out', true)
        ->expectAttribute('laravel.job.timeout', 60)
        ->expectAttribute('laravel.job.released', false)
        ->expectAttribute('laravel.job.deleted', false);

    expect($span->span['status']['code'])->toBe(SpanStatusCode::Error);
    expect($span->span['status']['message'])->toBe('Job timed out after 60 seconds');
})->skip(
    fn () => (new ReflectionClass(JobTimedOut::class))->getConstructor()->getNumberOfParameters() < 3,
    'The timeout was only added to JobTimedOut in Laravel 13',
);

it('reads a timeout the worker passes as a string', function () {
    $flare = setupFlare(alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    $job = fakeSyncJob();

    $recorder = app(JobRecorder::class);
    $recorder->recordProcessing(new JobProcessing('redis', $job));
    $recorder->recordTimedOut(new JobTimedOut('redis', $job, '60'));

    $flare->tracer->endTrace();

    $span = FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(0)
        ->expectAttribute('laravel.job.timeout', 60);

    expect($span->span['status']['message'])->toBe('Job timed out after 60 seconds');
})->skip(
    fn () => (new ReflectionClass(JobTimedOut::class))->getConstructor()->getNumberOfParameters() < 3,
    'The timeout was only added to JobTimedOut in Laravel 13',
);

it('ends the job span as a failure when the job times out without a known timeout', function () {
    $flare = setupFlare(alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    $job = fakeSyncJob();

    $recorder = app(JobRecorder::class);
    $recorder->recordProcessing(new JobProcessing('redis', $job));
    $recorder->recordTimedOut(new JobTimedOut('redis', $job));

    $flare->tracer->endTrace();

    $span = FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(0)
        ->expectAttribute('laravel.job.timed_out', true)
        ->expectMissingAttribute('laravel.job.timeout');

    expect($span->span['status']['code'])->toBe(SpanStatusCode::Error);
    expect($span->span['status']['message'])->toBe('Job timed out');
});

it('flushes the subtask trace when the job times out', function () {
    setupFlare(alwaysSampleTraces: true, isUsingSubtasks: true);

    $job = fakeSyncJob();

    $recorder = app(JobRecorder::class);
    $recorder->recordProcessing(new JobProcessing('redis', $job));
    $recorder->recordTimedOut(new JobTimedOut('redis', $job));

    FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(0)
        ->expectType(SpanType::Job)
        ->expectEnded()
        ->expectAttribute('laravel.job.timed_out', true);
});

it('records a job interruption as a span event without ending the span', function () {
    $flare = setupFlare(alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    $job = fakeSyncJob();
    $signal = 15;

    $recorder = app(JobRecorder::class);
    $recorder->recordProcessing(new JobProcessing('redis', $job));
    $recorder->recordInterrupted(new JobInterrupted('redis', $job, $signal));
    $recorder->recordProcessed(new JobProcessed('redis', $job));

    $flare->tracer->endTrace();

    FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(0)
        ->expectType(SpanType::Job)
        ->expectEnded()
        ->expectAttribute('laravel.job.success', true)
        ->expectSpanEventCount(1)
        ->expectSpanEvent(0)
        ->expectName('Job interrupted')
        ->expectType(SpanEventType::Custom)
        ->expectAttribute('laravel.job.interrupted', true)
        ->expectAttribute('laravel.job.signal', $signal);
})->skip(
    fn () => ! class_exists(JobInterrupted::class),
    'JobInterrupted was only added in Laravel 13.31',
);

it('ignores a job interruption when no job span is open', function () {
    $flare = setupFlare(alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    expect(app(JobRecorder::class)->recordInterrupted(
        new JobInterrupted('redis', fakeSyncJob(), 15)
    ))->toBeNull();

    $flare->tracer->endTrace();
})->skip(
    fn () => ! class_exists(JobInterrupted::class),
    'JobInterrupted was only added in Laravel 13.31',
);

it('ends a leftover subtask before the worker reserves the next job', function () {
    setupFlare(alwaysSampleTraces: true, isUsingSubtasks: true);

    $job = fakeSyncJob();

    $recorder = app(JobRecorder::class);
    $recorder->recordProcessing(new JobProcessing('redis', $job));

    expect(app(Lifecycle::class)->getStage())->toBe(LifecycleStage::Subtask);

    event(new Looping('redis', 'default'));

    expect(app(Lifecycle::class)->getStage())->toBe(LifecycleStage::Idle);

    FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(0)
        ->expectType(SpanType::Job);

    $recorder->recordProcessing(new JobProcessing('redis', $job));
    $recorder->recordProcessed(new JobProcessed('redis', $job));

    FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(0)
        ->expectType(SpanType::Job)
        ->expectEnded()
        ->expectAttribute('laravel.job.success', true);
});

it('resets the recorders kept by a failed job before the worker reserves the next job', function () {
    $flare = setupFlare(alwaysSampleTraces: true, isUsingSubtasks: true);

    $job = fakeSyncJob();

    $recorder = app(JobRecorder::class);
    $recorder->recordProcessing(new JobProcessing('redis', $job));

    $flare->context('order_id', 123);

    $recorder->recordExceptionOccurred(new JobExceptionOccurred('redis', $job, new Exception('Job failed')));

    $flare->report(new Exception('Job failed'));

    FakeApi::lastReport()->expectAttribute('context.custom', ['order_id' => 123]);

    event(new Looping('redis', 'default'));

    expect(app(Lifecycle::class)->getStage())->toBe(LifecycleStage::Idle);

    $flare->report(new Exception('Lost the connection while reserving the next job'));

    FakeApi::lastReport()->expectMissingAttribute('context.custom');
});

it('keeps the job span as parent of spans recorded after the job reported a handled exception', function (?string $traceparent) {
    setupFlare(
        fn (FlareConfig $config) => $config->collectRedisCommands(),
        alwaysSampleTraces: true,
        isUsingSubtasks: true,
    );

    $job = fakeSyncJob($traceparent);

    $recorder = app(JobRecorder::class);
    $recorder->recordProcessing(new JobProcessing('redis', $job));

    report(new Exception('Handled'));

    event(new CommandExecuted('zrem', ['queues:default:reserved', 'payload'], 0.9, new class() {
        public function getName(): string
        {
            return 'default';
        }
    }));

    $recorder->recordProcessed(new JobProcessed('redis', $job));

    $trace = FakeApi::lastTrace();

    $jobSpan = $trace->expectSpan(SpanType::Job);

    $trace->expectSpan(SpanType::RedisCommand)->expectParentId($jobSpan);
})->with([
    'job starts its own trace' => [null],
    'job continues the trace of a request' => ['00-1234567890abcdef1234567890abcdef-fedcba9876543210-01'],
]);

it('does not unserialize a traced job', function () {
    config()->set('database.default', 'testing');
    config()->set('database.connections.testing', [
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]);

    Schema::create('posts', function ($table) {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });

    $job = new SyncJob(app(), json_encode([
        'displayName' => SerializesModelsJob::class,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'data' => [
            'commandName' => SerializesModelsJob::class,
            'command' => serialize(new SerializesModelsJob(Post::create(['name' => 'Flare']))),
        ],
    ]), 'redis', 'default');

    setupFlare(alwaysSampleTraces: true, isUsingSubtasks: true);

    $recorder = app(JobRecorder::class);
    $recorder->recordProcessing(new JobProcessing('redis', $job));
    $recorder->recordProcessed(new JobProcessed('redis', $job));

    FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(SpanType::Job)
        ->expectAttribute('laravel.job.class', SerializesModelsJob::class)
        ->expectMissingAttribute('laravel.job.properties');
});

it('adds the properties of a failed job without tracing the queries restoring its models', function () {
    config()->set('database.default', 'testing');
    config()->set('database.connections.testing', [
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]);

    Schema::create('posts', function ($table) {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });

    $job = new SyncJob(app(), json_encode([
        'displayName' => SerializesModelsJob::class,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'data' => [
            'commandName' => SerializesModelsJob::class,
            'command' => serialize(new SerializesModelsJob(Post::create(['name' => 'Flare']))),
        ],
    ]), 'redis', 'default');

    setupFlare(alwaysSampleTraces: true, isUsingSubtasks: true);

    $exception = new Exception('Failed');

    $recorder = app(JobRecorder::class);
    $recorder->recordProcessing(new JobProcessing('redis', $job));
    $recorder->recordExceptionOccurred(new JobExceptionOccurred('redis', $job, $exception));

    app(ExceptionHandler::class)->report($exception);

    FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectSpan(SpanType::Job)
        ->expectAttribute('laravel.job.success', false)
        ->expectAttribute('laravel.job.properties', ['subject' => 'id:1']);

    FakeApi::lastReport()
        ->expectEvent(SpanType::Job)
        ->expectAttribute('laravel.job.properties', ['subject' => 'id:1']);
});

function fakeSyncJob(?string $traceparent = null): Job
{
    return new SyncJob(app(), json_encode(array_filter([
        'displayName' => 'App\\Jobs\\SendNewsletter',
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'data' => ['commandName' => 'App\\Jobs\\SendNewsletter', 'command' => ''],
        Ids::FLARE_TRACE_PARENT => $traceparent,
    ])), 'redis', 'default');
}
