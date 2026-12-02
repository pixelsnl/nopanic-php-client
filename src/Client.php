<?php

namespace NoPanic\Client;

use NoPanic\Client\Context\Censor;
use NoPanic\Client\Context\CommandContext;
use NoPanic\Client\Context\EnvironmentContext;
use NoPanic\Client\Context\EventTrail;
use NoPanic\Client\Context\RequestContext;
use NoPanic\Client\Contracts\ContextProvider;
use NoPanic\Client\Contracts\Sender;
use NoPanic\Client\Contracts\Store;
use NoPanic\Client\Exceptions\TestException;
use NoPanic\Client\Report\ExceptionSerializer;
use NoPanic\Client\Report\FrameCollector;
use NoPanic\Client\Report\ReportFactory;
use NoPanic\Client\Store\GuardedStore;
use NoPanic\Client\Store\StoreFactory;
use NoPanic\Client\Transport\ReportThrottle;
use NoPanic\Client\Transport\Transport;
use Throwable;

class Client
{
    /**
     * Derived from the namespace itself rather than written out, so it stays
     * right in a bundled copy whose namespace has been given a prefix.
     */
    private const OWN_NAMESPACE = __NAMESPACE__.'\\';

    private FrameCollector $frames;

    private ReportFactory $factory;

    private EventTrail $trail;

    private Transport $transport;

    private ReportThrottle $throttle;

    private bool $isCli;

    private bool $isReporting = false;

    private bool $shutdownRegistered = false;

    /** @var list<ContextProvider> */
    private array $builtInProviders;

    /** @var list<ContextProvider> */
    private array $providers = [];

    /** @var array<string, array<string, mixed>> */
    private array $manualAttributes = [];

    /** @var array<string, mixed> */
    private array $manualUser = [];

    /** @var array<string, string|null> */
    private array $manualEntryPoint = [];

    /** @var (callable(array<string, mixed>): ?array<string, mixed>)|null */
    private $beforeSend;

    /** @var list<array{signature: string, payload: array<string, mixed>}> */
    private array $pending = [];

    /** @var array<string, int> */
    private array $pendingCounts = [];

    /** @var array<string, int> */
    private array $droppedBeforeSending = [];

    public function __construct(
        private Config $config,
        ?Sender $sender = null,
        ?Store $store = null,
        ?bool $isCli = null,
    ) {
        $this->isCli = $isCli ?? PHP_SAPI === 'cli';

        $guardedStore = $store === null
            ? StoreFactory::make($config)
            : ($store instanceof GuardedStore ? $store : new GuardedStore($store));

        $this->frames = new FrameCollector($config);
        $this->factory = new ReportFactory($config, new ExceptionSerializer($this->frames));
        $this->trail = new EventTrail($config);
        $this->transport = new Transport($config, $sender ?? Transport::defaultSender(), $guardedStore);
        $this->throttle = new ReportThrottle($config, $guardedStore);

        $censor = new Censor($config);
        $this->builtInProviders = [
            new EnvironmentContext,
            new RequestContext($censor, $config, null, null, null, null, $this->isCli),
            new CommandContext($censor, null, $this->isCli),
        ];
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function report(Throwable $exception, bool $sendNow = false): void
    {
        if ($this->isReporting) {
            return;
        }

        $this->isReporting = true;

        try {
            if (! $this->config->isActive() || $this->shouldSkip($exception)) {
                return;
            }

            // Building the payload (frames, snippets, context) is the costly
            // part, so a report that would be dropped is dropped before that.
            $signature = $exception::class.'|'.$exception->getFile().'|'.$exception->getLine();

            if ($sendNow || $this->isCli) {
                $suppressedCount = $this->throttle->attempt($signature);

                if ($suppressedCount !== null) {
                    $this->send($this->buildPayload($exception), $suppressedCount);
                }

                return;
            }

            if ($this->hasReachedPendingCap($signature)) {
                $this->droppedBeforeSending[$signature] = ($this->droppedBeforeSending[$signature] ?? 0) + 1;

                return;
            }

            $this->defer($signature, $this->buildPayload($exception));
        } catch (Throwable) {
        } finally {
            $this->isReporting = false;
        }
    }

    public function flush(): void
    {
        if ($this->isReporting) {
            return;
        }

        $this->isReporting = true;

        try {
            $pending = $this->pending;
            $dropped = $this->droppedBeforeSending;
            $this->pending = [];
            $this->pendingCounts = [];
            $this->droppedBeforeSending = [];

            foreach ($pending as $report) {
                try {
                    $this->throttleAndSend($report['signature'], $report['payload']);
                } catch (Throwable) {
                }
            }

            foreach ($dropped as $signature => $times) {
                $this->throttle->recordSkipped((string) $signature, $times);
            }
        } catch (Throwable) {
        } finally {
            $this->isReporting = false;
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function context(string $group, array $values): void
    {
        try {
            $this->manualAttributes[$group] = array_replace($this->manualAttributes[$group] ?? [], $values);
        } catch (Throwable) {
        }
    }

    /**
     * @param  array<string, mixed>  $user
     */
    public function user(array $user): void
    {
        try {
            if ($this->config->sendUser) {
                $this->manualUser = array_replace($this->manualUser, $user);
            }
        } catch (Throwable) {
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function event(string $type, array $data): void
    {
        try {
            $this->trail->record($type, $data);
        } catch (Throwable) {
        }
    }

    public function entryPoint(string $type, string $identifier, ?string $handler = null): void
    {
        try {
            $entryPoint = ['type' => $type, 'identifier' => $identifier];

            if ($handler !== null) {
                $entryPoint['handler'] = $handler;
            }

            $this->manualEntryPoint = array_replace($this->manualEntryPoint, $entryPoint);
        } catch (Throwable) {
        }
    }

    public function addContextProvider(ContextProvider $provider): void
    {
        $this->providers[] = $provider;
    }

    /**
     * @param  callable(array<string, mixed>): ?array<string, mixed>  $callback
     */
    public function beforeSend(callable $callback): void
    {
        $this->beforeSend = $callback;
    }

    /**
     * @param  callable(string): bool  $detector
     */
    public function applicationFrames(callable $detector): void
    {
        try {
            $this->frames->detectApplicationFramesUsing(static function (string $path) use ($detector): bool {
                try {
                    return (bool) $detector($path);
                } catch (Throwable) {
                    return false;
                }
            });
        } catch (Throwable) {
        }
    }

    private function shouldSkip(Throwable $exception): bool
    {
        foreach ($this->config->ignore as $class) {
            if ($exception instanceof $class) {
                return true;
            }
        }

        return ! $exception instanceof TestException && str_starts_with($exception::class, self::OWN_NAMESPACE);
    }

    /**
     * @return array{entry_point: ?array<string, mixed>, attributes: array<string, array<string, mixed>>, user: ?array<string, mixed>}
     */
    private function collectContext(): array
    {
        $attributes = [];
        $entryPoint = [];
        $user = [];

        foreach (array_merge($this->builtInProviders, $this->providers) as $provider) {
            try {
                $provided = $provider->provide();
                $providedAttributes = [];

                foreach ($this->arrayOf($provided['attributes'] ?? null) as $group => $values) {
                    if (is_array($values)) {
                        $providedAttributes[$group] = array_replace($attributes[$group] ?? [], $values);
                    }
                }

                $providedEntryPoint = $this->arrayOf($provided['entry_point'] ?? null);
                $providedUser = $this->arrayOf($provided['user'] ?? null);
            } catch (Throwable) {
                continue;
            }

            $attributes = array_replace($attributes, $providedAttributes);
            $entryPoint = array_replace($entryPoint, $providedEntryPoint);
            $user = array_replace($user, $providedUser);
        }

        foreach ($this->manualAttributes as $group => $values) {
            $attributes[$group] = array_replace($attributes[$group] ?? [], $values);
        }

        $entryPoint = array_replace($entryPoint, $this->manualEntryPoint);
        $user = array_replace($user, $this->manualUser);

        return [
            'entry_point' => $entryPoint === [] ? null : $entryPoint,
            'attributes' => $attributes,
            'user' => $this->config->sendUser && $user !== [] ? $user : null,
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function arrayOf(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(Throwable $exception): array
    {
        return $this->factory->make($exception, $this->collectContext(), $this->trail->all());
    }

    private function hasReachedPendingCap(string $signature): bool
    {
        return ($this->pendingCounts[$signature] ?? 0) >= max(1, $this->config->reportsPerErrorPerMinute);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function defer(string $signature, array $payload): void
    {
        $this->pending[] = ['signature' => $signature, 'payload' => $payload];
        $this->pendingCounts[$signature] = ($this->pendingCounts[$signature] ?? 0) + 1;

        $this->registerShutdownFlush();
    }

    private function registerShutdownFlush(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }

        $this->shutdownRegistered = true;

        register_shutdown_function(function (): void {
            // A report deferred after this flush, for example from a later
            // shutdown function, needs a shutdown flush of its own. Resetting it
            // here rather than in flush() keeps workers that flush after every
            // request from registering a shutdown function each time.
            $this->shutdownRegistered = false;

            try {
                $this->flush();
            } catch (Throwable) {
            }
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function throttleAndSend(string $signature, array $payload): void
    {
        $suppressedCount = $this->throttle->attempt($signature);

        if ($suppressedCount !== null) {
            $this->send($payload, $suppressedCount);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(array $payload, int $suppressedCount): void
    {
        $payload['suppressed_count'] = $suppressedCount;

        if ($this->beforeSend !== null) {
            try {
                $payload = ($this->beforeSend)($payload);
            } catch (Throwable) {
                return;
            }

            if (! is_array($payload)) {
                return;
            }
        }

        $this->transport->sendReport($payload);
    }
}
