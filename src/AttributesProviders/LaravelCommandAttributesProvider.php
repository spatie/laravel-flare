<?php

namespace Spatie\LaravelFlare\AttributesProviders;

use Illuminate\Support\Facades\Artisan;
use Spatie\FlareClient\AttributesProviders\SymfonyInputCommandAttributesProvider;
use Symfony\Component\Console\Input\InputInterface;

class LaravelCommandAttributesProvider extends SymfonyInputCommandAttributesProvider
{
    public function __construct(
        InputInterface $input,
        string $command,
        ?string $commandClass = null,
    ) {
        parent::__construct($input, $command, $commandClass ?? $this->resolveCommandClass($command));
    }

    public function entryPointHandlerType(): ?string
    {
        return 'laravel_command';
    }

    /** @return array<int, string> */
    protected function getArguments(): array
    {
        $arguments = $this->input->getArguments();

        $options = array_slice(parent::getArguments(), count(array_filter($arguments)));

        $arguments = array_map(
            fn (mixed $argument) => is_array($argument) ? implode(',', $argument) : (string) $argument,
            array_values(array_filter($this->bindPositionalArguments($arguments))),
        );

        return [...$arguments, ...$options];
    }

    /**
     * Artisan::call() prepends the command name as a positional parameter. Symfony
     * Console before 8.2 keeps such a value under its integer key instead of the
     * argument it fills, which puts the command name after the other arguments.
     *
     * @param array<int|string, mixed> $arguments
     *
     * @return array<int|string, mixed>
     */
    protected function bindPositionalArguments(array $arguments): array
    {
        $names = array_values(array_filter(array_keys($arguments), is_string(...)));

        foreach ($arguments as $key => $value) {
            if (is_string($key)) {
                continue;
            }

            if (! isset($names[$key])) {
                continue;
            }

            $arguments[$names[$key]] = $value;

            unset($arguments[$key]);
        }

        return $arguments;
    }

    protected function resolveCommandClass(string $command): ?string
    {
        $instance = Artisan::all()[$command] ?? null;

        return is_object($instance) ? $instance::class : null;
    }
}
