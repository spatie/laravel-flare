<?php

namespace Spatie\LaravelFlare\AttributesProviders;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Spatie\FlareClient\Contracts\AttributesProvider;
use Spatie\FlareClient\Support\Redactor;
use Spatie\LaravelFlare\Support\LivewireComponentFinder;

class LivewireAttributesProvider implements AttributesProvider
{
    /** @param array<string> $ignoreLivewireComponents */
    public function __construct(
        protected LivewireComponentFinder $livewireComponentFinder,
        protected Request $request,
        protected Redactor $redactor,
        protected array $ignoreLivewireComponents = [],
    ) {
    }

    /**
     * Livewire sends each snapshot as a JSON string and each update as a dotted path,
     * neither of which the redactor can look into.
     *
     * @param array<int, mixed> $components
     *
     * @return array<int, mixed>
     */
    public static function expandComponents(array $components): array
    {
        foreach ($components as $index => $component) {
            if (! is_array($component)) {
                continue;
            }

            if (is_string($component['snapshot'] ?? null)) {
                $components[$index]['snapshot'] = json_decode($component['snapshot'], true) ?? $component['snapshot'];
            }

            if (is_array($component['updates'] ?? null)) {
                $components[$index]['updates'] = Arr::undot($component['updates']);
            }
        }

        return $components;
    }

    public function toArray(): array
    {
        $manager = $this->livewireComponentFinder->manager();
        $originalUrl = $manager?->originalUrl();

        return [
            'http.request.method' => $manager?->originalMethod(),
            'url.full' => $originalUrl,
            'url.scheme' => $originalUrl !== null ? parse_url($originalUrl, PHP_URL_SCHEME) : null,
            'url.path' => $originalUrl !== null ? parse_url($originalUrl, PHP_URL_PATH) : null,
            'url.query' => $originalUrl !== null ? parse_url($originalUrl, PHP_URL_QUERY) : null,
            'livewire.components' => $this->getLivewire(),
        ];
    }

    protected function getLivewire(): array
    {
        if ($this->request->has('components')) {
            $data = [];

            foreach (self::expandComponents($this->request->input('components')) as $component) {
                $snapshot = $component['snapshot'];

                $class = $this->livewireComponentFinder->findClass($snapshot['memo']['name']);

                if (in_array($class, $this->ignoreLivewireComponents)) {
                    continue;
                }

                $data[] = [
                    'component_class' => $class ?? null,
                    'data' => $this->redactor->censorBody($snapshot['data'] ?? []),
                    'memo' => $snapshot['memo'],
                    'updates' => $this->redactor->censorBody($component['updates']),
                    'calls' => $component['calls'],
                ];
            }

            return $data;
        }

        $componentId = $this->request->input('fingerprint.id');
        $componentAlias = $this->request->input('fingerprint.name');

        if ($componentAlias === null) {
            return [];
        }

        try {
            $componentClass = $this->livewireComponentFinder->manager()?->getClass($componentAlias);
        } catch (Exception) {
            $componentClass = null;
        }

        $updates = $this->request->input('updates') ?? [];

        return [
            [
                'component_class' => $componentClass,
                'component_alias' => $componentAlias,
                'component_id' => $componentId,
                'data' => $this->redactor->censorBody($this->resolveData()),
                'updates' => $this->redactor->censorBody($this->resolveUpdates($updates)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function resolveData(): array
    {
        $data = $this->request->input('serverMemo.data') ?? [];

        $dataMeta = $this->request->input('serverMemo.dataMeta') ?? [];

        foreach ($dataMeta['modelCollections'] ?? [] as $key => $value) {
            $data[$key] = array_merge($data[$key] ?? [], $value);
        }

        foreach ($dataMeta['models'] ?? [] as $key => $value) {
            $data[$key] = array_merge($data[$key] ?? [], $value);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    protected function resolveUpdates(array $updates): array
    {
        return array_map(function (array $update) {
            $update['payload'] = Arr::except($update['payload'] ?? [], ['id']);

            return $update;
        }, $updates);
    }
}
