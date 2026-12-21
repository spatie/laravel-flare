<?php

use Illuminate\Http\Request;
use Spatie\FlareClient\Support\Redactor;
use Spatie\LaravelFlare\AttributesProviders\LaravelRequestAttributesProvider;
use Spatie\LaravelFlare\Support\LivewireComponentFinder;
use Spatie\LaravelFlare\Tests\TestClasses\FakeLivewireManager;

beforeEach(function () {
    $this->livewireManager = resolve(FakeLivewireManager::class);

    app()->instance('livewire', $this->livewireManager);
});

it('returns the url', function () {
    $request = Request::create('/route', 'GET');

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(),
        app(LivewireComponentFinder::class),
        $request,
    ))->toArray();

    expect($attributes['url.full'])->toBe('http://localhost/route');
});

it('returns the cookies', function () {
    $request = Request::create('/route', 'GET', [], ['cookie' => 'noms']);

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(),
        app(LivewireComponentFinder::class),
        $request,
    ))->toArray();

    expect($attributes['http.request.cookies'])->toBe(['cookie' => 'noms']);
});

it('censors body fields inside livewire snapshots and updates', function () {
    $request = Request::create('/livewire/update', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_LIVEWIRE' => '1',
    ], content: json_encode([
        'components' => [
            [
                'snapshot' => json_encode([
                    'data' => [
                        'password' => 'secret-password',
                        'form' => [['password' => 'nested-password'], ['s' => 'arr']],
                        'label' => 'Alerts',
                    ],
                    'memo' => ['name' => 'notification-settings'],
                ]),
                'updates' => [
                    'password' => 'secret-password',
                    'destination.token' => 'secret-token',
                    'label' => 'Updated',
                ],
                'calls' => [],
            ],
        ],
    ]));

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(censorBodyFields: ['password', 'token']),
        app(LivewireComponentFinder::class),
        $request,
    ))->toArray();

    $component = $attributes['http.request.body.contents']['components'][0];

    expect($component['snapshot'])->toBe([
        'data' => [
            'password' => '<CENSORED:string>',
            'form' => [['password' => '<CENSORED:string>'], ['s' => 'arr']],
            'label' => 'Alerts',
        ],
        'memo' => ['name' => 'notification-settings'],
    ]);

    expect($component['updates'])->toBe([
        'password' => '<CENSORED:string>',
        'destination' => ['token' => '<CENSORED:string>'],
        'label' => 'Updated',
    ]);
});

it('leaves snapshots untouched outside livewire requests', function () {
    $request = Request::create('/livewire/update', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
    ], content: json_encode([
        'components' => [
            ['snapshot' => json_encode(['data' => ['password' => 'secret-password']])],
        ],
    ]));

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(censorBodyFields: ['password']),
        app(LivewireComponentFinder::class),
        $request,
    ))->toArray();

    expect($attributes['http.request.body.contents']['components'][0]['snapshot'])->toBeString();
});

it('returns the url and method of the page that holds the livewire component', function () {
    $request = Request::create('/livewire/update', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_LIVEWIRE' => '1',
        'HTTP_REFERER' => 'http://localhost/page',
    ], content: json_encode([
        'components' => [
            [
                'snapshot' => json_encode([
                    'data' => [],
                    'memo' => ['name' => 'component-a', 'path' => 'settings', 'method' => 'GET'],
                ]),
                'updates' => [],
                'calls' => [],
            ],
        ],
    ]));

    app()->instance('request', $request);

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(),
        app(LivewireComponentFinder::class),
        $request,
        includeLivewireComponents: true,
    ))->toArray();

    expect($attributes)
        ->{'url.full'}->toBe('http://localhost/settings')
        ->{'url.path'}->toBe('/settings')
        ->{'http.request.method'}->toBe('GET');
});

it('returns livewire component information', function () {
    $this->livewireManager->addAlias('fake-component', 'fake-class');

    $request = Request::create('/livewire/update', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_LIVEWIRE' => '1',
        'HTTP_REFERER' => 'http://localhost/page',
    ], content: json_encode([
        'fingerprint' => ['id' => 'component-id', 'name' => 'fake-component'],
    ]));

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(),
        app(LivewireComponentFinder::class),
        $request,
        includeLivewireComponents: true,
    ))->toArray();

    expect($attributes['livewire.components'][0])
        ->component_id->toBe('component-id')
        ->component_alias->toBe('fake-component')
        ->component_class->toBe('fake-class');
});

it('returns livewire component information when the component does not exist', function () {
    $request = Request::create('/livewire/update', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_LIVEWIRE' => '1',
        'HTTP_REFERER' => 'http://localhost/page',
    ], content: json_encode([
        'fingerprint' => ['id' => 'component-id', 'name' => 'unknown-component'],
    ]));

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(),
        app(LivewireComponentFinder::class),
        $request,
        includeLivewireComponents: true,
    ))->toArray();

    expect($attributes['livewire.components'][0])
        ->component_alias->toBe('unknown-component')
        ->component_class->toBeNull();
});

it('removes ids from livewire update payloads', function () {
    $request = Request::create('/livewire/update', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_LIVEWIRE' => '1',
        'HTTP_REFERER' => 'http://localhost/page',
    ], content: json_encode([
        'fingerprint' => ['id' => 'component-id', 'name' => 'fake-component'],
        'updates' => [
            [
                'type' => 'callMethod',
                'payload' => ['id' => 'remove-me', 'method' => 'chang', 'params' => ['a']],
            ],
        ],
    ]));

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(),
        app(LivewireComponentFinder::class),
        $request,
        includeLivewireComponents: true,
    ))->toArray();

    expect($attributes['livewire.components'][0]['updates'][0]['payload'])->toBe([
        'method' => 'chang',
        'params' => ['a'],
    ]);
});

it('combines livewire data into one payload', function () {
    $request = Request::create('/livewire/update', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_LIVEWIRE' => '1',
        'HTTP_REFERER' => 'http://localhost/page',
    ], content: json_encode([
        'fingerprint' => ['id' => 'component-id', 'name' => 'fake-component'],
        'serverMemo' => [
            'data' => [
                'string' => 'Ruben',
                'modelCollection' => [],
                'model' => [],
            ],
            'dataMeta' => [
                'modelCollections' => [
                    'modelCollection' => ['class' => 'App\Models\User', 'id' => [1, 2]],
                ],
                'models' => [
                    'model' => ['class' => 'App\Models\User', 'id' => 1],
                ],
            ],
        ],
    ]));

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(),
        app(LivewireComponentFinder::class),
        $request,
        includeLivewireComponents: true,
    ))->toArray();

    expect($attributes['livewire.components'][0]['data'])->toBe([
        'string' => 'Ruben',
        'modelCollection' => ['class' => 'App\Models\User', 'id' => [1, 2]],
        'model' => ['class' => 'App\Models\User', 'id' => 1],
    ]);
});

it('returns the data, updates and calls of every livewire component', function () {
    $request = Request::create('/livewire/update', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_LIVEWIRE' => '1',
        'HTTP_REFERER' => 'http://localhost/page',
    ], content: json_encode([
        'components' => [
            [
                'snapshot' => json_encode(['data' => ['count' => 1], 'memo' => ['name' => 'component-a']]),
                'updates' => [],
                'calls' => [['method' => 'increment', 'params' => []]],
            ],
            [
                'snapshot' => json_encode(['data' => ['title' => 'hello'], 'memo' => ['name' => 'component-b']]),
                'updates' => ['title' => 'world'],
                'calls' => [],
            ],
        ],
    ]));

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(),
        app(LivewireComponentFinder::class),
        $request,
        includeLivewireComponents: true,
    ))->toArray();

    [$componentA, $componentB] = $attributes['livewire.components'];

    expect($componentA)
        ->memo->toBe(['name' => 'component-a'])
        ->data->toBe(['count' => 1])
        ->updates->toBe([])
        ->calls->toBe([['method' => 'increment', 'params' => []]]);

    expect($componentB)
        ->memo->toBe(['name' => 'component-b'])
        ->data->toBe(['title' => 'hello'])
        ->updates->toBe(['title' => 'world'])
        ->calls->toBe([]);
});

it('censors body fields in the livewire components attribute', function () {
    $request = Request::create('/livewire/update', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_LIVEWIRE' => '1',
        'HTTP_REFERER' => 'http://localhost/page',
    ], content: json_encode([
        'components' => [
            [
                'snapshot' => json_encode([
                    'data' => ['password' => 'secret-password', 'label' => 'Alerts'],
                    'memo' => ['name' => 'component-a'],
                ]),
                'updates' => [
                    'form.password' => 'typed-password',
                    'label' => 'Updated',
                ],
                'calls' => [],
            ],
        ],
    ]));

    $attributes = (new LaravelRequestAttributesProvider(
        new Redactor(censorBodyFields: ['password']),
        app(LivewireComponentFinder::class),
        $request,
        includeLivewireComponents: true,
    ))->toArray();

    expect($attributes['livewire.components'][0])
        ->data->toBe(['password' => '<CENSORED:string>', 'label' => 'Alerts'])
        ->updates->toBe(['form' => ['password' => '<CENSORED:string>'], 'label' => 'Updated']);
});
