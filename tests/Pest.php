<?php

use Dotenv\Dotenv;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Schema;
use Spatie\FlareClient\Flare;
use Spatie\FlareClient\FlareMiddleware\AddJobInformation;
use Spatie\FlareClient\Tests\Shared\FakeApi;
use Spatie\FlareClient\Tests\Shared\FakeIds;
use Spatie\FlareClient\Tests\Shared\FakeTime;
use Spatie\LaravelFlare\Facades\Flare as FlareFacade;
use Spatie\LaravelFlare\FlareConfig;
use Spatie\LaravelFlare\FlareServiceProvider;
use Spatie\LaravelFlare\Support\CollectsResolver;
use Spatie\LaravelFlare\Tests\stubs\Jobs\SerializesModelsJob;
use Spatie\LaravelFlare\Tests\TestCase;
use Workbench\App\Models\Post;

uses(TestCase::class)->beforeEach(function () {
    FakeIds::reset();
    FakeApi::reset();
    AddJobInformation::clearLatestJobInfo();
})->in(__DIR__);

if (file_exists(__DIR__.'/../.env')) {
    $dotEnv = Dotenv::createImmutable(__DIR__.'/..');

    $dotEnv->load();
}

/**
 * @param ?Closure(FlareConfig):void $closure
 */
function setupFlare(
    ?Closure $closure = null,
    bool $withoutApiKey = false,
    bool $alwaysSampleTraces = false,
    bool $isUsingSubtasks = false,
): Flare {
    $config = new FlareConfig(
        apiToken: $withoutApiKey ? null : 'fake-api-key',
        collectsResolver: CollectsResolver::class,
    );

    $config->useDefaults();

    $config->trace(false);
    $config->log(true);

    if ($alwaysSampleTraces) {
        $config->trace(true);
        $config->alwaysSampleTraces();
    }

    $config->api = FakeApi::class;

    if (FakeTime::isSetup()) {
        $config->time = FakeTime::class;
    }

    if (FakeIds::isSetup()) {
        $config->ids = FakeIds::class;
    }

    if ($closure) {
        $closure($config);
    }

    app()->singleton(FlareConfig::class, fn () => $config);

    $provider = new FlareServiceProvider(
        resolve(Application::class),
        isUsingSubtasksClosure: $isUsingSubtasks ? fn () => true : null,
    );

    app()->register($provider);

    $flare = app()->make(Flare::class);

    class_exists(Exceptions::class)
        ? FlareFacade::handles(new Exceptions(app(ExceptionHandler::class)))
        : FlareFacade::handles();

    return $flare;
}

function serializesModelsSyncJob(): Job
{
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

    $command = new SerializesModelsJob(Post::create(['name' => 'Flare']));

    return new SyncJob(app(), json_encode([
        'displayName' => SerializesModelsJob::class,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'data' => ['commandName' => SerializesModelsJob::class, 'command' => serialize($command)],
    ]), 'redis', 'default');
}
