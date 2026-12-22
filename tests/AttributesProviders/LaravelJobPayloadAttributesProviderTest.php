<?php

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use function Livewire\invade;
use Spatie\LaravelFlare\AttributesProviders\LaravelJobPayloadAttributesProvider;
use Spatie\LaravelFlare\Tests\stubs\Jobs\QueueableJob;
use Spatie\LaravelFlare\Tests\stubs\Jobs\SerializesModelsJob;
use Workbench\App\Models\Post;

function jobPayloadAttributes(Job|ShouldQueue $job, ?string $connectionName = null): array
{
    if ($job instanceof ShouldQueue) {
        $queue = invade(new SyncQueue());
        $queue->setContainer(app());

        $job = $queue->resolveJob($queue->createPayload($job, null, []), null);
    }

    return LaravelJobPayloadAttributesProvider::fromJob($job, $connectionName)->toArray();
}

it('can provide attributes for a job', function () {
    setupFlare();

    $attributes = jobPayloadAttributes(new QueueableJob([]));

    expect($attributes)
        ->toHaveKey('laravel.job.name', QueueableJob::class)
        ->toHaveKey('laravel.job.class', QueueableJob::class)
        ->toHaveKey('laravel.job.uuid')
        ->toHaveKey('laravel.job.queue.name', 'sync')
        ->not->toHaveKey('laravel.job.properties');
});

it('can set the connection name from the outside', function () {
    setupFlare();

    $attributes = jobPayloadAttributes(new QueueableJob([]), 'sync');

    expect($attributes)->toHaveKey('laravel.job.queue.connection_name', 'sync');
});

it('can read the job settings from the payload', function () {
    setupFlare();

    $job = new QueueableJob(
        property: [],
        retryUntilValue: CarbonImmutable::create(2020, 05, 16, 12, 0, 0),
        tries: 5,
        maxExceptions: 10,
        timeout: 120
    );

    $attributes = jobPayloadAttributes($job);

    expect($attributes['laravel.job.max_tries'])->toEqual(5);
    expect($attributes['laravel.job.max_exceptions'])->toEqual(10);
    expect($attributes['laravel.job.timeout'])->toEqual(120);
    expect($attributes['laravel.job.retry_until'])->toEqual(1589630400000000000);
});

it('can read the attributes some queue drivers and Laravel versions add to the payload', function () {
    setupFlare();

    $job = new SyncJob(app(), json_encode([
        'uuid' => 'fake-uuid',
        'displayName' => 'App\\Jobs\\SendNewsletter',
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'deleteWhenMissingModels' => true,
        'pushedAt' => '1589630400.5',
        'attempts' => 2,
        'tags' => ['newsletter'],
        'data' => [
            'commandName' => 'App\\Jobs\\SendNewsletter',
            'command' => '',
            'batchId' => 'fake-batch-id',
        ],
    ]), 'redis', 'default');

    expect(jobPayloadAttributes($job))
        ->toHaveKey('laravel.job.uuid', 'fake-uuid')
        ->toHaveKey('laravel.job.delete_when_missing_models', true)
        ->toHaveKey('laravel.job.pushed_at', 1589630400500000000)
        ->toHaveKey('laravel.job.attempts', 2)
        ->toHaveKey('laravel.job.tags', ['newsletter'])
        ->toHaveKey('laravel.job.batch_id', 'fake-batch-id');
});

it('can record a closure job', function () {
    setupFlare();

    $attributes = jobPayloadAttributes(CallQueuedClosure::create(function () {
        return 'Hello, World!';
    }));

    expect($attributes['laravel.job.class'])->toEqual(CallQueuedClosure::class);
    expect($attributes['laravel.job.name'])->toEqual('Closure (LaravelJobPayloadAttributesProviderTest.php:'.(__LINE__ - 5).')');
});

it('can read the class of a job that is still an object while it is queued', function () {
    $provider = new LaravelJobPayloadAttributesProvider(
        ['displayName' => QueueableJob::class, 'data' => ['commandName' => new QueueableJob([])]],
        'redis',
        'default',
    );

    expect($provider->jobClass())->toBe(QueueableJob::class);
    expect($provider->toArray())
        ->toHaveKey('laravel.job.queue.connection_name', 'redis')
        ->toHaveKey('laravel.job.queue.name', 'default');
});

it('does not unserialize the job', function () {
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

    setupFlare();

    $job = new SerializesModelsJob(Post::create(['name' => 'Flare']));

    DB::enableQueryLog();

    $attributes = jobPayloadAttributes($job);

    expect(DB::getQueryLog())->toBeEmpty();
    expect($attributes)->not->toHaveKey('laravel.job.properties');
});

it('can handle a job with an unserializeable payload', function () {
    setupFlare();

    $payload = json_encode([
        'job' => 'Fake Job Name',
    ]);

    $job = new RedisJob(
        app(Container::class),
        app(RedisQueue::class),
        $payload,
        $payload,
        'redis',
        'default'
    );

    $attributes = jobPayloadAttributes($job);

    expect($attributes['laravel.job.queue.connection_name'])->toEqual('redis');
    expect($attributes['laravel.job.queue.name'])->toEqual('default');
});
