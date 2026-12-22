<?php

namespace Spatie\LaravelFlare\AttributesProviders;

use Error;
use Exception;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Spatie\Backtrace\Arguments\ReduceArgumentPayloadAction;
use Spatie\FlareClient\Contracts\AttributesProvider;

class LaravelJobCommandAttributesProvider implements AttributesProvider
{
    public function __construct(
        protected ReduceArgumentPayloadAction $reduceArgumentPayloadAction,
        protected Job $job,
        protected int $maxChainedJobReportingDepth = 3,
    ) {
    }

    public function toArray(): array
    {
        try {
            $data = $this->job->payload()['data'] ?? [];

            if (is_string($data)) {
                $data = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
            }

            $command = $data['command'] ?? null;

            $command = is_string($command)
                ? $this->resolveObjectFromCommand($command)
                : $command;

            if (! is_object($command)) {
                return [];
            }

            return $this->resolveCommandProperties($command, $this->maxChainedJobReportingDepth);
        } catch (Exception) {
            return [];
        }
    }

    /** @return array<string, mixed> */
    protected function resolveCommandProperties(object $command, int $maxChainDepth): array
    {
        $jobProperties = collect((new ReflectionClass($command))->getProperties())
            ->mapWithKeys(function (ReflectionProperty $property) use ($command) {
                try {
                    return [$property->name => $property->getValue($command)];
                } catch (Error) {
                    return [];
                }
            });

        $attributes = [];

        if ($jobProperties->get('after_commit') !== null) {
            $attributes['laravel.job.after_commit'] = $jobProperties->get('after_commit');
        }

        if ($jobProperties->get('delay') !== null) {
            $attributes['laravel.job.delay'] = $jobProperties->get('delay');
        }

        if ($jobProperties->get('connection') !== null) {
            $attributes['laravel.job.queue.connection_name'] = $jobProperties->get('connection');
        }

        if ($jobProperties->get('chainConnection') !== null) {
            $attributes['laravel.job.chain.queue.connection_name'] = $jobProperties->get('chainConnection');
        }

        if ($jobProperties->get('chainQueue') !== null) {
            $attributes['laravel.job.chain.queue.name'] = $jobProperties->get('chainQueue');
        }

        if ($jobProperties->get('batchId') !== null) {
            $attributes['laravel.job.batch_id'] = $jobProperties->get('batchId');
        }

        if ($jobProperties->get('deleteWhenMissingModels') !== null) {
            $attributes['laravel.job.delete_when_missing_models'] = $jobProperties->get('deleteWhenMissingModels');
        }

        $propertiesToIgnore = [
            'job',
            'closure',
            'fakeBatch',
            'connection',
            'queue',
            'delay',
            'afterCommit',
            'middleware',
            'chained',
            'chainConnection',
            'chainQueue',
            'chainCatchCallbacks',
            'batchId',
            'failureCallbacks',
            'deleteWhenMissingModels',
            'messageGroup',
            'deduplicator',
            'debounceOwner',
            'uniqueLockOwner',
            'tries',
        ];

        $properties = $jobProperties
            ->reject(fn (mixed $value, string $name) => in_array($name, $propertiesToIgnore))
            ->map(fn (mixed $value) => $this->reduceArgumentPayloadAction->reduce($value)->value);

        $chain = $jobProperties->has('chained')
            ? $this->resolveJobChain($jobProperties->get('chained'), $maxChainDepth)
            : [];

        if ($properties->isNotEmpty()) {
            $attributes['laravel.job.properties'] = $properties->all();
        }

        if (! empty($chain)) {
            $attributes['laravel.job.chain.jobs'] = $chain;
        }

        return $attributes;
    }

    /** @param array<string, mixed> $chainedCommands */
    protected function resolveJobChain(array $chainedCommands, int $maxDepth): array
    {
        if ($maxDepth === 0) {
            return [];
        }

        return array_map(
            function (string $command) use ($maxDepth) {
                $commandObject = $this->resolveObjectFromCommand($command);

                $attributes = [
                    'laravel.job.class' => get_class($commandObject),
                ];

                if (
                    method_exists($commandObject, 'displayName')
                    && $commandObject->displayName() !== $attributes['laravel.job.class']
                ) {
                    $attributes['laravel.job.name'] = $commandObject->displayName();
                }

                return array_merge(
                    $attributes,
                    $this->resolveCommandProperties($commandObject, $maxDepth - 1)
                );
            },
            $chainedCommands
        );
    }

    protected function resolveObjectFromCommand(string $command): object
    {
        if (Str::startsWith($command, 'O:')) {
            return unserialize($command);
        }

        $app = app();

        if ($app->bound(Encrypter::class)) {
            return unserialize($app[Encrypter::class]->decrypt($command));
        }

        throw new RuntimeException('Unable to extract job payload.');
    }
}
