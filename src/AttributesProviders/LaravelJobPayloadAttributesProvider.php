<?php

namespace Spatie\LaravelFlare\AttributesProviders;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Exception;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Jobs\RedisJob;
use Spatie\FlareClient\Contracts\JobAttributesProvider;
use Spatie\FlareClient\Contracts\SamplingAttributesProvider;
use Spatie\FlareClient\Time\TimeHelper;

class LaravelJobPayloadAttributesProvider implements JobAttributesProvider, SamplingAttributesProvider
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        protected array $payload,
        protected ?string $connectionName = null,
        protected ?string $queueName = null,
    ) {
    }

    public static function fromJob(Job $job, ?string $connectionName = null): self
    {
        return new self(
            self::resolvePayload($job),
            $connectionName ?? $job->getConnectionName(),
            $job->getQueue(),
        );
    }

    public function toArray(): array
    {
        return array_filter([
            'laravel.job.name' => $this->jobName(),
            'laravel.job.class' => $this->jobClass(),
            'laravel.job.queue.connection_name' => $this->connectionName,
            'laravel.job.queue.name' => $this->queueName,
            'laravel.job.uuid' => $this->payload['uuid'] ?? null,
            'laravel.job.max_tries' => $this->payload['maxTries'] ?? null,
            'laravel.job.max_exceptions' => $this->payload['maxExceptions'] ?? null,
            'laravel.job.fail_on_timeout' => $this->payload['failOnTimeout'] ?? null,
            'laravel.job.backoff' => $this->payload['backoff'] ?? null,
            'laravel.job.timeout' => $this->payload['timeout'] ?? null,
            'laravel.job.retry_until' => isset($this->payload['retryUntil'])
                ? TimeHelper::seconds($this->payload['retryUntil'])
                : null,
            'laravel.job.pushed_at' => $this->resolvePushedAt(),
            'laravel.job.attempts' => $this->payload['attempts'] ?? null,
            'laravel.job.tags' => $this->payload['tags'] ?? null,
            'laravel.job.batch_id' => $this->payload['data']['batchId'] ?? null,
            'laravel.job.delete_when_missing_models' => $this->payload['deleteWhenMissingModels'] ?? null,
        ]);
    }

    public function jobName(): string
    {
        return $this->payload['displayName'] ?? 'Unknown';
    }

    public function jobClass(): ?string
    {
        $command = $this->payload['data']['commandName'] ?? null;

        return match (true) {
            is_string($command) => $command,
            is_object($command) => $command::class,
            default => null,
        };
    }

    public function entryPointHandlerName(): ?string
    {
        return null;
    }

    public function entryPointHandlerType(): ?string
    {
        return 'laravel_job';
    }

    public function entryPointHandlerIdentifier(): ?string
    {
        return $this->jobName();
    }

    public function samplingAttributes(): array
    {
        return [
            'laravel.job.queue.name' => $this->queueName,
            'laravel.job.queue.connection_name' => $this->connectionName,
        ];
    }

    public function isBatched(): bool
    {
        if (! empty($this->payload['data']['batchId'])) {
            return true;
        }

        $command = $this->payload['data']['command'] ?? null;

        return is_object($command) && ! empty($command->batchId ?? null);
    }

    /** @return array<string, mixed> */
    protected static function resolvePayload(Job $job): array
    {
        if (! $job instanceof RedisJob) {
            return $job->payload();
        }

        try {
            return json_decode($job->getReservedJob(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Exception) {
            return $job->payload();
        }
    }

    protected function resolvePushedAt(): ?int
    {
        $pushedAt = $this->payload['pushedAt'] ?? null;

        if (! is_string($pushedAt) && ! is_numeric($pushedAt)) {
            return null;
        }

        $pushedAt = (string) $pushedAt;

        try {
            $pushedAt = str_contains($pushedAt, '.')
                ? CarbonImmutable::createFromFormat('U.u', $pushedAt)
                : CarbonImmutable::createFromFormat('U', $pushedAt);
        } catch (InvalidFormatException) {
            return null;
        }

        if (! $pushedAt) {
            return null;
        }

        return $pushedAt->getTimestamp() * 1_000_000_000 + (int) $pushedAt->format('u') * 1_000;
    }
}
