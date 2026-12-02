<?php

use NoPanic\Client\NoPanic;
use NoPanic\Client\Tests\Support\IngestServer;

/**
 * @param  list<string>  $ini
 * @param  array<string, string>  $environment
 * @return array{stdout: string, stderr: string, exitCode: int}
 */
function runScript(string $name, IngestServer $server, array $ini = [], array $environment = []): array
{
    $command = [PHP_BINARY, '-d', 'display_errors=stderr'];

    foreach ($ini as $setting) {
        array_push($command, '-d', $setting);
    }

    $command[] = __DIR__.'/../Fixtures/scripts/'.$name;

    // The throttle store lives in the temp dir, so give every run its own.
    $tempDir = sys_get_temp_dir().'/nopanic-e2e-'.bin2hex(random_bytes(6));
    mkdir($tempDir);

    $process = proc_open(
        $command,
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), [
            'NOPANIC_KEY' => 'test-key',
            'NOPANIC_ENDPOINT' => $server->url(),
            'NOPANIC_STAGE' => 'production',
            'TMPDIR' => $tempDir,
        ], $environment),
    );

    expect($process)->toBeResource();

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $exitCode = -1;
    $deadline = microtime(true) + 30;

    while (true) {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($process);

        if (! $status['running']) {
            $exitCode = $status['exitcode'];
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);

            break;
        }

        if (microtime(true) > $deadline) {
            proc_terminate($process);

            break;
        }

        usleep(20000);
    }

    proc_close($process);

    foreach (glob($tempDir.'/{,*/}*', GLOB_BRACE) ?: [] as $leftover) {
        is_file($leftover) && unlink($leftover);
    }

    foreach (glob($tempDir.'/*', GLOB_ONLYDIR) ?: [] as $directory) {
        rmdir($directory);
    }

    rmdir($tempDir);

    return ['stdout' => $stdout, 'stderr' => $stderr, 'exitCode' => $exitCode];
}

/**
 * @return list<array<string, mixed>>
 */
function receivedReports(IngestServer $server): array
{
    return array_map(
        static fn (array $request): array => json_decode($request['body'], true),
        $server->requests(),
    );
}

beforeEach(function () {
    $this->server = new IngestServer;
});

afterEach(function () {
    $this->server->stop();
});

it('reports an uncaught exception exactly once and keeps the exit code', function () {
    $result = runScript('uncaught.php', $this->server);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]['exception']['class'])->toBe('RuntimeException')
        ->and($reports[0]['exception']['message'])->toBe('boom uncaught')
        ->and($result['exitCode'])->toBe(255)
        ->and($result['stdout'])->toBe('')
        ->and($result['stderr'])->toContain('Uncaught RuntimeException: boom uncaught');
});

it('reports a fatal error from the shutdown function as an ErrorException', function () {
    $result = runScript('fatal.php', $this->server, ['memory_limit=16M']);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]['exception']['class'])->toBe('ErrorException')
        ->and($reports[0]['exception']['message'])->toContain('Allowed memory size')
        ->and($result['exitCode'])->toBe(255)
        ->and($result['stdout'])->toBe('');
});

it('reports running out of memory through many small allocations without a fatal of its own', function () {
    $result = runScript('out-of-memory.php', $this->server, ['memory_limit=16M']);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]['exception']['class'])->toBe('ErrorException')
        ->and($reports[0]['exception']['message'])->toContain('Allowed memory size')
        ->and($result['exitCode'])->toBe(255)
        ->and($result['stderr'])->toContain('Allowed memory size')
        ->and($result['stderr'])->not->toContain(dirname(__DIR__, 2).'/src/');
});

it('reports running out of memory when ini_set and ini_get are disabled', function () {
    $result = runScript('out-of-memory.php', $this->server, ['memory_limit=16M', 'disable_functions=ini_set,ini_get']);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]['exception']['message'])->toContain('Allowed memory size')
        ->and($reports[0]['attributes']['environment']['php_version'])->toBe(PHP_VERSION)
        ->and($reports[0]['attributes']['environment'])->not->toHaveKey('memory_limit')
        ->and($result['exitCode'])->toBe(255)
        ->and($result['stderr'])->not->toContain(dirname(__DIR__, 2).'/src/');
});

it('reports an error once when the previous handler ends the process', function () {
    $result = runScript('exiting-handler.php', $this->server);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]['exception']['class'])->toBe('ErrorException')
        ->and($reports[0]['exception']['message'])->toBe('careful now')
        ->and($result['exitCode'])->toBe(1)
        ->and($result['stdout'])->toBe("error-page:careful now\n")
        ->and($result['stderr'])->toBe('');
});

it('reports both the error and the out-of-memory fatal when the previous handler runs out of memory', function () {
    $result = runScript('out-of-memory-handler.php', $this->server, ['memory_limit=16M']);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(2)
        ->and($reports[0]['exception']['class'])->toBe('ErrorException')
        ->and($reports[0]['exception']['message'])->toBe('before running out')
        ->and($reports[1]['exception']['class'])->toBe('ErrorException')
        ->and($reports[1]['exception']['message'])->toContain('Allowed memory size')
        ->and($result['exitCode'])->toBe(255)
        ->and(substr_count($result['stderr'], 'Fatal error:'))->toBe(1)
        // PHP 8.5 prints a backtrace for fatals, which names our handler as the caller.
        ->and($result['stderr'])->not->toContain(' in '.dirname(__DIR__, 2).'/src/');
});

it('does not report a suppressed error when the previous handler ends the process', function () {
    $result = runScript('exiting-handler-suppressed.php', $this->server);

    expect($this->server->requests())->toBe([])
        ->and($result['exitCode'])->toBe(1)
        ->and($result['stdout'])->toBe("error-page:quiet\n");
});

it('reports a fatal once and sends the deferred report when a fatal handler of the platform hands it over and ends the process', function (string $fatal, string $class, string $message) {
    $result = runScript('handle-fatal.php', $this->server, ['memory_limit=16M'], ['NOPANIC_TEST_FATAL' => $fatal]);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(2)
        ->and($reports[0]['exception']['class'])->toBe($class)
        ->and($reports[0]['exception']['message'])->toContain($message)
        ->and($reports[1]['exception']['message'])->toBe('deferred earlier in the request')
        ->and($result['stdout'])->toBe("error-page\n")
        ->and($result['exitCode'])->toBe(1)
        ->and($result['stderr'])->not->toContain('Warning:');
})->with([
    'undefined function' => ['undefined-function', 'Error', 'Call to undefined function'],
    'out of memory' => ['out-of-memory', 'ErrorException', 'Allowed memory size'],
]);

it('reports a fatal and the deferred report once when a fatal handler of the platform hands it over and lets the shutdown continue', function (string $fatal, string $class, string $message) {
    $result = runScript('handle-fatal-without-exit.php', $this->server, ['memory_limit=16M'], ['NOPANIC_TEST_FATAL' => $fatal]);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(2)
        ->and($reports[0]['exception']['class'])->toBe($class)
        ->and($reports[0]['exception']['message'])->toContain($message)
        ->and($reports[1]['exception']['message'])->toBe('deferred earlier in the request')
        ->and($result['stdout'])->toBe("error-page\n")
        ->and($result['exitCode'])->toBe(255)
        ->and($result['stderr'])->not->toContain('Warning:');
})->with([
    'undefined function' => ['undefined-function', 'Error', 'Call to undefined function'],
    'out of memory' => ['out-of-memory', 'ErrorException', 'Allowed memory size'],
]);

it('reports a warning and lets the script continue', function () {
    $result = runScript('warning.php', $this->server);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]['exception']['class'])->toBe('ErrorException')
        ->and($reports[0]['exception']['message'])->toBe('careful now')
        ->and($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toBe("continued\n")
        ->and($result['stderr'])->toContain('Warning: careful now');
});

it('sends a report that is deferred after the shutdown flush already ran', function () {
    $result = runScript('late-shutdown-warning.php', $this->server);
    $reports = receivedReports($this->server);

    expect(array_column(array_column($reports, 'exception'), 'message'))->toBe(['during the request', 'in a later shutdown function'])
        ->and($result['stdout'])->toBe("done\n");
});

it('skips suppressed and masked errors but still calls the previous handler', function () {
    $result = runScript('suppressed.php', $this->server);

    expect($this->server->requests())->toBe([])
        ->and($result['stdout'])->toBe("previous:quiet\nprevious:old\ndone\n");
});

it('reports an error and an exception once each and still calls the previous handlers', function () {
    $result = runScript('previous-handler.php', $this->server);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(2)
        ->and(array_column(array_column($reports, 'exception'), 'class'))->toBe(['ErrorException', 'LogicException'])
        ->and($result['stdout'])->toBe("error-handler:careful now\nexception-handler:went wrong\n")
        ->and($result['stderr'])->toBe('');
});

it('does not let PHP handle an error the previous handler returned null for', function () {
    $result = runScript('previous-handler-null.php', $this->server);

    expect(receivedReports($this->server))->toHaveCount(1)
        ->and($result['stdout'])->toBe("handled:careful now\n")
        ->and($result['stderr'])->not->toContain('Warning:');
});

it('reports an error that a previous handler converts to an uncaught exception once', function () {
    $result = runScript('converting-handler-uncaught.php', $this->server);
    $reports = receivedReports($this->server);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]['exception']['class'])->toBe('ErrorException')
        ->and($reports[0]['exception']['message'])->toBe('converted')
        ->and($result['exitCode'])->toBe(255)
        ->and($result['stdout'])->toBe('')
        ->and($result['stderr'])->toContain('Uncaught ErrorException: converted');
});

it('does not report an error that a previous handler converts to an exception the app catches', function () {
    $result = runScript('converting-handler-caught.php', $this->server);

    expect($this->server->requests())->toBe([])
        ->and($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toBe("caught:converted\n");
});

it('reports through the most recent client when init is called again', function () {
    $result = runScript('reinit-inactive.php', $this->server);

    expect($this->server->requests())->toBe([])
        ->and($result['stdout'])->toBe("done\n");
});

it('registers the handlers only once when init is called twice', function () {
    $result = runScript('reinit-active.php', $this->server);

    expect(receivedReports($this->server))->toHaveCount(1)
        ->and($result['stdout'])->toBe("done\n");
});

it('does nothing before init and registers no handlers for an inactive config', function () {
    NoPanic::report(new RuntimeException('ignored'));
    NoPanic::context('group', ['a' => 1]);
    NoPanic::user(['id' => 1]);
    NoPanic::event('type', []);
    NoPanic::entryPoint('web', 'GET /');

    expect(NoPanic::client())->toBeNull();

    $before = set_error_handler(static fn (): bool => false);
    restore_error_handler();

    $client = NoPanic::init(['key' => 'test-key', 'stage' => 'local']);

    $after = set_error_handler(static fn (): bool => false);
    restore_error_handler();

    expect($client->config()->isActive())->toBeFalse()
        ->and(NoPanic::client())->toBe($client)
        ->and($after)->toBe($before);
});
