<?php

use NoPanic\Client\Config;
use NoPanic\Client\Console\Application;
use NoPanic\Client\Console\Output;
use NoPanic\Client\Store\StoreFactory;
use NoPanic\Client\Tests\Support\IngestServer;

/**
 * @param  list<string>  $arguments
 * @return array{stdout: string, stderr: string, exitCode: int}
 */
function runCli(array $arguments, string $workingDirectory): array
{
    $out = fopen('php://memory', 'w+');
    $err = fopen('php://memory', 'w+');

    $exitCode = (new Application(new Output($out, $err), $workingDirectory))->run(array_merge(['nopanic'], $arguments));

    rewind($out);
    rewind($err);

    return ['stdout' => (string) stream_get_contents($out), 'stderr' => (string) stream_get_contents($err), 'exitCode' => $exitCode];
}

/**
 * @param  array<string, mixed>  $options
 */
function writeConfigFile(string $directory, array $options): void
{
    file_put_contents($directory.'/nopanic.php', '<?php return '.var_export($options, true).';');
}

function runGit(string $directory, string ...$arguments): void
{
    $process = proc_open(
        array_merge(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com'], $arguments),
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $directory,
    );
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($process);
}

beforeEach(function () {
    $this->server = new IngestServer;
    $this->directory = sys_get_temp_dir().'/nopanic-cli-'.bin2hex(random_bytes(6));
    mkdir($this->directory);
    putenv('NOPANIC_ENDPOINT='.$this->server->url());
    putenv('TMPDIR='.$this->directory);
});

afterEach(function () {
    $this->server->stop();
    putenv('TMPDIR');

    exec('rm -rf '.escapeshellarg($this->directory));
});

it('sends a test exception and shows the status', function () {
    putenv('NOPANIC_KEY=cli-key');

    $result = runCli(['test'], $this->directory);
    $requests = $this->server->requests();
    $payload = json_decode($requests[0]['body'], true);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toContain('HTTP 202')
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]['headers']['x-nopanic-key'])->toBe('cli-key')
        ->and($payload['exception']['class'])->toBe('NoPanic\Client\Exceptions\TestException')
        ->and($payload['exception']['message'])->toBe('This is a test exception from the NoPanic CLI.');
});

it('says so when the stage is not active but sends the test anyway', function () {
    putenv('NOPANIC_KEY=cli-key');
    putenv('NOPANIC_STAGE=local');

    $result = runCli(['test'], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toContain('not active for stage "local"')
        ->and($this->server->requests())->toHaveCount(1);
});

it('explains a rejected key and exits with 1', function (string $command) {
    putenv('NOPANIC_KEY=cli-key');
    $this->server->respondWith(401);

    $result = runCli([$command, '--version=1.0.0'], $this->directory);

    expect($result['exitCode'])->toBe(1)
        ->and($result['stderr'])->toContain('NoPanic rejected the key. Check NOPANIC_KEY.');
})->with(['test', 'deploy']);

it('fails without a key', function (string $command) {
    $result = runCli([$command, '--version=1.0.0'], $this->directory);

    expect($result['exitCode'])->toBe(1)
        ->and($result['stderr'])->toContain('No NoPanic key. Set NOPANIC_KEY or pass --key.')
        ->and($this->server->requests())->toBeEmpty();
})->with(['test', 'deploy']);

it('reports an unreachable server', function () {
    putenv('NOPANIC_KEY=cli-key');
    putenv('NOPANIC_ENDPOINT=http://127.0.0.1:'.IngestServer::freePort().'/api/v1/reports');

    $result = runCli(['test'], $this->directory);

    expect($result['exitCode'])->toBe(1)
        ->and($result['stderr'])->toContain('Could not reach NoPanic.');
});

it('posts the version, commit and stage of a deploy', function () {
    putenv('NOPANIC_KEY=cli-key');

    $result = runCli(['deploy', '--version=2.4.0', '--commit=abc'], $this->directory);
    $requests = $this->server->requests();

    expect($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toContain('Deploy 2.4.0 recorded.')
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]['method'])->toBe('POST')
        ->and($requests[0]['uri'])->toBe('/api/v1/deploys')
        ->and(json_decode($requests[0]['body'], true))->toBe(['version' => '2.4.0', 'commit' => 'abc', 'stage' => 'production']);
});

it('defaults the version and commit to the git commit', function () {
    putenv('NOPANIC_KEY=cli-key');
    runGit($this->directory, 'init', '--quiet');
    runGit($this->directory, 'commit', '--quiet', '--allow-empty', '-m', 'first');

    $result = runCli(['deploy'], $this->directory);
    $body = json_decode($this->server->requests()[0]['body'], true);

    expect($result['exitCode'])->toBe(0)
        ->and($body['commit'])->toMatch('/^[0-9a-f]{40}$/')
        ->and($body['version'])->toBe(substr($body['commit'], 0, strlen($body['version'])))
        ->and(strlen($body['version']))->toBeLessThan(40);
});

it('uses the application version for a deploy before the git commit', function () {
    putenv('NOPANIC_KEY=cli-key');
    putenv('NOPANIC_APP_VERSION=3.1.0');
    runGit($this->directory, 'init', '--quiet');
    runGit($this->directory, 'commit', '--quiet', '--allow-empty', '-m', 'first');

    runCli(['deploy'], $this->directory);
    runCli(['deploy', '--version=3.2.0'], $this->directory);
    putenv('NOPANIC_APP_VERSION');
    writeConfigFile($this->directory, ['application_version' => '3.3.0']);
    runCli(['deploy'], $this->directory);

    $bodies = array_map(fn (array $request) => json_decode($request['body'], true), $this->server->requests());

    expect(array_column($bodies, 'version'))->toBe(['3.1.0', '3.2.0', '3.3.0'])
        ->and($bodies[0]['commit'])->toMatch('/^[0-9a-f]{40}$/');
});

it('sends a null commit outside git when a version is given', function () {
    putenv('NOPANIC_KEY=cli-key');

    runCli(['deploy', '--version=1.0.0'], $this->directory);

    expect(json_decode($this->server->requests()[0]['body'], true)['commit'])->toBeNull();
});

it('fails when no version can be determined', function () {
    putenv('NOPANIC_KEY=cli-key');

    $result = runCli(['deploy'], $this->directory);

    expect($result['exitCode'])->toBe(1)
        ->and($result['stderr'])->toContain('No version')
        ->and($this->server->requests())->toBeEmpty();
});

it('sends nothing for a deploy when the stage is not active', function () {
    writeConfigFile($this->directory, ['key' => 'file-key', 'stage' => 'local', 'endpoint' => $this->server->url()]);

    $result = runCli(['deploy', '--version=1.0.0'], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toContain('not active for stage "local"')
        ->and($this->server->requests())->toBeEmpty();
});

it('lets nopanic.php, the environment and --key override each other in that order', function () {
    writeConfigFile($this->directory, ['key' => 'file-key', 'endpoint' => $this->server->url()]);
    putenv('NOPANIC_ENDPOINT');

    runCli(['test'], $this->directory);
    putenv('NOPANIC_KEY=env-key');
    runCli(['test'], $this->directory);
    runCli(['test', '--key=flag-key'], $this->directory);

    expect(array_map(fn (array $request) => $request['headers']['x-nopanic-key'], $this->server->requests()))
        ->toBe(['file-key', 'env-key', 'flag-key']);
});

it('ignores a nopanic.php that does not return an array', function () {
    file_put_contents($this->directory.'/nopanic.php', '<?php return "nope";');
    putenv('NOPANIC_KEY=cli-key');

    $result = runCli(['test'], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stderr'])->toContain('Ignoring nopanic.php: it must return an array.');
});

it('ignores a nopanic.php that throws', function () {
    file_put_contents($this->directory.'/nopanic.php', '<?php throw new RuntimeException("broken");');
    putenv('NOPANIC_KEY=cli-key');

    $result = runCli(['test'], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stderr'])->toContain('Ignoring nopanic.php: broken');
});

it('shows the help and exits with 1 for an unknown command or option', function (array $arguments) {
    $result = runCli($arguments, $this->directory);

    expect($result['exitCode'])->toBe(1)
        ->and($result['stdout'])->toContain('Usage:');
})->with([[['bogus']], [[]], [['test', '--nope']]]);

it('prints the help for bin/nopanic without arguments', function () {
    $process = proc_open(
        [PHP_BINARY, __DIR__.'/../../bin/nopanic'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $stdout = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);

    expect(proc_close($process))->toBe(1)
        ->and($stdout)->toContain('Usage:')
        ->and(str_starts_with((string) file_get_contents(__DIR__.'/../../bin/nopanic'), "#!/usr/bin/env php\n"))->toBeTrue()
        ->and(is_executable(__DIR__.'/../../bin/nopanic'))->toBeTrue();
});

it('sends the test exception even while the shared store says sending is paused', function () {
    putenv('NOPANIC_KEY=cli-key');
    StoreFactory::make(Config::fromArray([]))->put('nopanic:paused-until', time() + 600, 600);

    $result = runCli(['test'], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toContain('HTTP 202')
        ->and($this->server->requests())->toHaveCount(1);
});

it('ignores a nopanic.php with a parse error', function () {
    file_put_contents($this->directory.'/nopanic.php', '<?php return [;');
    putenv('NOPANIC_KEY=cli-key');

    $result = runCli(['test'], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stderr'])->toContain('Ignoring nopanic.php:')
        ->and($result['stdout'])->not->toContain('Parse error');
});

it('uses a nopanic.php that echoes without letting the echo reach the output', function () {
    file_put_contents($this->directory.'/nopanic.php', '<?php echo "noisy"; return ["key" => "file-key"];');

    $result = runCli(['test'], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->not->toContain('noisy')
        ->and($this->server->requests()[0]['headers']['x-nopanic-key'])->toBe('file-key');
});

it('accepts snake_case options in nopanic.php', function () {
    putenv('NOPANIC_ENDPOINT');
    writeConfigFile($this->directory, ['key' => 'file-key', 'stage' => 'qa', 'enabled_environments' => ['qa'], 'endpoint' => $this->server->url()]);

    $result = runCli(['deploy', '--version=1.0.0'], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($this->server->requests())->toHaveCount(1);
});
