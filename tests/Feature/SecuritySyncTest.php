<?php

use NoPanic\Client\Console\Application;
use NoPanic\Client\Console\Output;
use NoPanic\Client\Tests\Support\IngestServer;

/**
 * @param  list<string>  $arguments
 * @return array{stdout: string, stderr: string, exitCode: int}
 */
function runSync(array $arguments, string $workingDirectory): array
{
    $out = fopen('php://memory', 'w+');
    $err = fopen('php://memory', 'w+');

    $exitCode = (new Application(new Output($out, $err), $workingDirectory))->run(array_merge(['nopanic', 'security-sync'], $arguments));

    rewind($out);
    rewind($err);

    return ['stdout' => (string) stream_get_contents($out), 'stderr' => (string) stream_get_contents($err), 'exitCode' => $exitCode];
}

beforeEach(function () {
    $this->server = new IngestServer;
    $this->directory = sys_get_temp_dir().'/nopanic-sync-'.bin2hex(random_bytes(6));
    mkdir($this->directory);
    copy(__DIR__.'/../Fixtures/composer.lock', $this->directory.'/composer.lock');
    file_put_contents($this->directory.'/nopanic.php', '<?php return '.var_export(['applicationPath' => $this->directory], true).';');
    putenv('NOPANIC_ENDPOINT='.$this->server->url());
    // The default store lives in the system temp directory, keyed on the key: a unique key isolates each test.
    $this->key = 'sync-key-'.bin2hex(random_bytes(6));
    $this->storeDirectory = sys_get_temp_dir().'/nopanic-'.substr(sha1($this->key), 0, 12);
    putenv('NOPANIC_KEY='.$this->key);
});

afterEach(function () {
    $this->server->stop();

    exec('rm -rf '.escapeshellarg($this->directory).' '.escapeshellarg($this->storeDirectory));
});

it('sends the packages with the php framework', function () {
    $result = runSync([], $this->directory);
    $requests = $this->server->requests();
    $body = json_decode($requests[0]['body'], true);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toContain('Sent 2 composer packages and 0 npm packages to NoPanic.')
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]['uri'])->toBe('/api/v1/security/sync')
        ->and($requests[0]['headers']['x-nopanic-key'])->toBe($this->key)
        ->and($body['stage'])->toBe('production')
        ->and($body['composer'][0])->toBe(['name' => 'laravel/framework', 'version' => 'v11.9.0'])
        ->and($body['npm'])->toBeNull()
        ->and($body['environment']['framework'])->toBe('php')
        ->and($body['environment']['environment'])->toBe('production')
        ->and($body['environment']['php_version'])->toBe(PHP_VERSION);
});

it('sends an empty composer list without a composer.lock', function () {
    unlink($this->directory.'/composer.lock');

    runSync([], $this->directory);

    expect(json_decode($this->server->requests()[0]['body'], true)['composer'])->toBe([]);
});

it('sends nothing when nothing changed since the last sync', function () {
    runSync([], $this->directory);
    $result = runSync([], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toContain('Nothing changed since the last security sync.')
        ->and($this->server->requests())->toHaveCount(1);
});

it('sends again with --force', function () {
    runSync([], $this->directory);
    $result = runSync(['--force'], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($this->server->requests())->toHaveCount(2);
});

it('sends again when the packages changed', function () {
    runSync([], $this->directory);
    file_put_contents($this->directory.'/composer.lock', json_encode(['packages' => [['name' => 'a/b', 'version' => '1.0.0']]]));
    runSync([], $this->directory);

    expect($this->server->requests())->toHaveCount(2);
});

it('exits 1 with the body when the data is rejected', function () {
    $this->server->respondWith(422);

    $result = runSync([], $this->directory);

    expect($result['exitCode'])->toBe(1)
        ->and($result['stderr'])->toContain('NoPanic rejected the security data (HTTP 422): {}');
});

it('does not remember a rejected sync', function () {
    $this->server->respondWith(422);
    runSync([], $this->directory);
    $this->server->respondWith(202);
    runSync([], $this->directory);

    expect($this->server->requests())->toHaveCount(2);
});

it('reports a rejected key, another failure and an unreachable server', function () {
    $this->server->respondWith(401);
    expect(runSync([], $this->directory)['stderr'])->toContain('NoPanic rejected the key. Check NOPANIC_KEY.');

    $this->server->respondWith(500);
    expect(runSync([], $this->directory)['stderr'])->toContain('NoPanic responded with HTTP status 500.');

    putenv('NOPANIC_ENDPOINT=http://127.0.0.1:'.IngestServer::freePort().'/api/v1/reports');
    expect(runSync([], $this->directory)['stderr'])->toContain('Could not reach NoPanic.');
});

it('fails without a key and skips an inactive stage', function () {
    putenv('NOPANIC_KEY');
    $result = runSync([], $this->directory);
    expect($result['exitCode'])->toBe(1)->and($result['stderr'])->toContain('No NoPanic key.');

    putenv('NOPANIC_KEY='.$this->key);
    putenv('NOPANIC_STAGE=local');
    $result = runSync([], $this->directory);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toContain('not active for stage "local"')
        ->and($this->server->requests())->toBeEmpty();
});
