<?php

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Schema;
use function Livewire\invade;
use Spatie\Backtrace\Arguments\ReduceArgumentPayloadAction;
use Spatie\LaravelFlare\AttributesProviders\LaravelJobCommandAttributesProvider;
use Spatie\LaravelFlare\Tests\stubs\Jobs\QueueableJob;
use Spatie\LaravelFlare\Tests\stubs\Jobs\SerializesModelsJob;
use Workbench\App\Models\Post;

function jobCommandAttributes(Job|ShouldQueue $job, int $maxChainedJobReportingDepth = 3): array
{
    if ($job instanceof ShouldQueue) {
        $queue = invade(new SyncQueue());
        $queue->setContainer(app());

        $job = $queue->resolveJob($queue->createPayload($job, null, []), null);
    }

    return (new LaravelJobCommandAttributesProvider(
        app(ReduceArgumentPayloadAction::class),
        $job,
        $maxChainedJobReportingDepth,
    ))->toArray();
}

it('can provide attributes for a job with properties', function () {
    setupFlare();

    $attributes = jobCommandAttributes(new QueueableJob([
        'int' => 42,
        'boolean' => true,
    ]));

    expect($attributes['laravel.job.properties']['property'])
        ->toHaveCount(2)
        ->toHaveKey('int', 42)
        ->toHaveKey('boolean', true);
});

it('can provide attributes for a job with properties which values will be reduced', function () {
    setupFlare();

    $attributes = jobCommandAttributes(new QueueableJob([
        'object' => new stdClass(),
    ]));

    expect($attributes['laravel.job.properties']['property'])
        ->toHaveKey('object', 'object (stdClass)');
});

it('can provide attributes for chained jobs', function () {
    setupFlare();

    $attributes = jobCommandAttributes(
        (new QueueableJob(['level-one']))->chain([
            new QueueableJob(['level-two-a']),
            (new QueueableJob(['level-two-b']))->chain([
                (new QueueableJob(['level-three'])),
            ]),
        ])
    );

    $chain = $attributes['laravel.job.chain.jobs'];

    expect($chain)->toHaveCount(2);

    expect($chain[0])
        ->toHaveCount(2)
        ->toHaveKey('laravel.job.class', QueueableJob::class)
        ->toHaveKey('laravel.job.properties', [
            'property' => ['level-two-a'],
        ]);

    expect($chain[1])
        ->toHaveCount(3)
        ->toHaveKey('laravel.job.class', QueueableJob::class)
        ->toHaveKey('laravel.job.properties', [
            'property' => ['level-two-b'],
        ])
        ->toHaveKey('laravel.job.chain.jobs');

    $nestedChain = $chain[1]['laravel.job.chain.jobs'];

    expect($nestedChain)->toHaveCount(1);

    expect($nestedChain[0])
        ->toHaveCount(2)
        ->toHaveKey('laravel.job.class', QueueableJob::class)
        ->toHaveKey('laravel.job.properties', [
            'property' => ['level-three'],
        ]);
});

it('can restrict the chain depth', function () {
    setupFlare();

    $attributes = jobCommandAttributes(
        (new QueueableJob(['level-one']))->chain([
            (new QueueableJob(['level-two-b']))->chain([
                (new QueueableJob(['level-three'])),
            ]),
        ]),
        maxChainedJobReportingDepth: 1
    );

    $chain = $attributes['laravel.job.chain.jobs'];

    expect($chain)->toHaveCount(1);
    expect($chain[0])->not()->toHaveKey('laravel.job.chain.jobs');
});

it('can disable including the chain', function () {
    setupFlare();

    $attributes = jobCommandAttributes(
        (new QueueableJob(['level-one']))->chain([
            (new QueueableJob(['level-two-b']))->chain([
                (new QueueableJob(['level-three'])),
            ]),
        ]),
        maxChainedJobReportingDepth: 0
    );

    expect($attributes)->not()->toHaveKey('laravel.job.chain.jobs');
});

it('reads the models of a job', function () {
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

    $attributes = jobCommandAttributes(new SerializesModelsJob(Post::create(['name' => 'Flare'])));

    expect($attributes['laravel.job.properties'])->toBe(['subject' => 'id:1']);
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

    expect(jobCommandAttributes($job))->toBe([]);
});
