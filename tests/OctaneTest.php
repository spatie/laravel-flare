<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Spatie\FlareClient\Enums\LifecycleStage;
use Spatie\FlareClient\Support\Lifecycle;
use Spatie\FlareClient\Tests\Shared\FakeApi;
use Spatie\FlareClient\Time\Time;
use Spatie\LaravelFlare\FlareServiceProvider;

beforeEach(function () {
    app()->instance('octane', new stdClass());
});

it('sends a separate trace for each task', function () {
    $flare = setupFlare(alwaysSampleTraces: true, isUsingSubtasks: true);

    $runTask = function (string $name) use ($flare) {
        $task = fn () => $flare->tracer->span($name, fn () => 'ok');

        event(new TaskReceived(app(), app(), $task));
        event(new TaskTerminated(app(), app(), $task, $task()));
    };

    $runTask('First task');

    expect(app(Lifecycle::class)->getStage())->toBe(LifecycleStage::Idle);

    FakeApi::assertTracesSent(1);
    FakeApi::lastTrace()->expectSpanCount(1)->expectSpan(0)->expectName('First task');

    $runTask('Second task');

    FakeApi::assertTracesSent(2);
    FakeApi::lastTrace()->expectSpanCount(1)->expectSpan(0)->expectName('Second task');
});

it('sends the report and trace of a task that throws', function () {
    $flare = setupFlare(alwaysSampleTraces: true, isUsingSubtasks: true);

    $task = fn () => $flare->tracer->span('Failing task', fn () => throw new Exception('Task failed'));

    event(new TaskReceived(app(), app(), $task));

    try {
        $task();
    } catch (Exception $exception) {
        app(ExceptionHandler::class)->report($exception);

        event(new WorkerErrorOccurred($exception, app()));
    }

    expect(app(Lifecycle::class)->getStage())->toBe(LifecycleStage::Idle);

    FakeApi::assertSent(reports: 1, traces: 1);
    FakeApi::lastReport()->expectMessage('Task failed');
    FakeApi::lastTrace()->expectSpanCount(1)->expectSpan(0)->expectName('Failing task');
});

it('continues the incoming traceparent of a request', function () {
    $flare = setupFlare(alwaysSampleTraces: true, isUsingSubtasks: true);

    $request = Request::create('/');
    $request->headers->set('traceparent', '00-1234567890abcdef1234567890abcdef-fedcba9876543210-01');

    event(new RequestReceived(app(), app(), $request));

    expect(app(Lifecycle::class)->getStage())->toBe(LifecycleStage::Subtask);
    expect($flare->tracer->currentTraceId())->toBe('1234567890abcdef1234567890abcdef');
    expect($flare->tracer->currentSpanId())->toBe('fedcba9876543210');
});

it('does not add terminating callbacks to the base application on every request', function () {
    setupFlare(isUsingSubtasks: true);

    $provider = new FlareServiceProvider(app(), isUsingSubtasksClosure: fn () => true);

    $provider->register();

    (fn () => $this->registeredTimeUnixNano = app(Time::class)->getCurrentTime())->call($provider);

    $provider->boot();

    $terminatingCallbackCount = fn () => count($this->terminatingCallbacks);

    $count = $terminatingCallbackCount->call(app());

    (clone app())->terminate();
    (clone app())->terminate();
    (clone app())->terminate();

    expect($terminatingCallbackCount->call(app()))->toBe($count);
});

it('terminates the lifecycle when not using subtasks', function () {
    setupFlare();

    $provider = new FlareServiceProvider(app(), isUsingSubtasksClosure: fn () => false);

    $provider->register();

    (fn () => $this->registeredTimeUnixNano = app(Time::class)->getCurrentTime())->call($provider);

    $provider->boot();

    app()->terminate();

    expect(app(Lifecycle::class)->getStage())->toBe(LifecycleStage::Terminated);
});
