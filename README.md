# NoPanic for PHP

Send unhandled exceptions, errors and fatals from any PHP application to NoPanic. The package has no dependencies besides `ext-json`. It works in plain PHP, in web requests and on the command line, and it is the base for framework packages.

## Requirements

* A NoPanic account and a project on [nopanic.app](https://nopanic.app)
* PHP 8.2 or higher
* `ext-json`
* Optional: `ext-curl` (reports are sent with a short timeout, a stream based fallback is used without it), `ext-apcu` (shares rate limiting between requests) and `psr/log` (for `Psr3Logger`)

## Installation

Before you install the package, [create an account on nopanic.app](https://nopanic.app/register) and add a project for your application. The project page shows the project key you need below.

```bash
composer require nopanic/php
```

Set your project key in the environment of the process:

```dotenv
NOPANIC_KEY=np_your_key_here
```

The key is read from the process environment (`getenv()`), and otherwise from `$_SERVER` and `$_ENV`, where dotenv loaders such as Symfony's put the variables of a `.env` file. A `.env` file is not loaded by this package, so make sure your server, container or `.env` loader sets the variable. You can also pass the key as an option.

Then call `init()` as early as possible, for example right after the Composer autoloader:

```php
require __DIR__.'/vendor/autoload.php';

NoPanic\Client\NoPanic::init();
```

Check the connection:

```bash
vendor/bin/nopanic test
```

The command sends a test exception, even when the package is not active in the current stage, and prints the result. It exits with a failure code when the key is missing, NoPanic cannot be reached or rejects the key. It never throws.

## When does it send?

The package never sends anything unless a key is set **and** the stage is in `enabledEnvironments` (by default `production`, `prod` and `staging`). Without a key, or in any other stage, `init()` does not register any handler and `report()` sends nothing.

The stage is resolved in this order: the `stage` option, the `NOPANIC_STAGE` variable, the `APP_ENV` variable, and finally `production`. Because of that last fallback, a server that sets none of them counts as production.

## What `init()` does

`init()` registers an exception handler, an error handler and a shutdown function, once per process. It returns the `Client`.

* **Call it as early as possible.** Only errors that happen after `init()` are seen.
* **Chain your own handlers.** NoPanic remembers the handlers that were registered before it and calls them, so your app behaves as before. A previous error handler runs before the error is reported. When it throws (for example to turn warnings into an `ErrorException`), the error itself is not reported: the exception is reported when it ends uncaught, and not at all when your app catches it. An error raised inside a shutdown function that was registered after NoPanic's cannot be reported when the previous error handler then ends the process with `exit`. When your app installs its own error or exception handler after `init()`, it must call the previous one (the return value of `set_error_handler()` and `set_exception_handler()`), otherwise NoPanic no longer sees those errors. Uncaught exceptions that end as fatals are still caught at shutdown.
* **Error level masks.** PHP cannot tell the level mask of an earlier error handler. A previous error handler that was registered with a mask receives all levels once NoPanic is registered, so filter on `$errno` inside it when you depend on the mask.
* **Reported:** uncaught exceptions, errors in the `errorLevels` option (by default everything except notices and deprecations), and fatal errors (`E_ERROR`, `E_PARSE`, `E_CORE_ERROR`, `E_COMPILE_ERROR`) at shutdown. A rethrown uncaught exception is reported once, not twice.
* **Not reported:** errors that are silenced with `@` or outside `error_reporting()`. The previous handler still receives them.
* **When it is sent.** On the command line a report is sent immediately. In a web request a handled exception that you report yourself is sent when the process shuts down, so the response is not delayed. Uncaught exceptions and fatal errors are sent immediately, because the process may not get further.
* **Long-running workers.** In workers that keep the process alive across requests (RoadRunner, FrankenPHP worker mode, queue workers that do not run under the CLI SAPI) the shutdown function only runs when the whole process ends. Call `NoPanic::client()?->flush()` after each request or job to send the pending reports.

## Configuration

Pass options to `init()` as an array:

```php
NoPanic\Client\NoPanic::init([
    'stage' => 'staging',
    'applicationVersion' => '1.4.2',
    'ignore' => [App\Exceptions\ExpectedException::class],
]);
```

Explicit options win over environment variables. The options are documented in camelCase, but the snake_case spelling (`send_user`, `enabled_environments`, `timeout_seconds`, ...) is accepted too. When both spellings of an option are given, camelCase wins.

| Option | Default | Meaning |
| --- | --- | --- |
| `key` | `NOPANIC_KEY` | Your project key. Without a key nothing is sent. |
| `endpoint` | `NOPANIC_ENDPOINT`, else `https://ingest.nopanic.app/api/v1/reports` | Where reports are posted. The `deploy` and `security-sync` commands use the scheme, host and port of it. |
| `stage` | `NOPANIC_STAGE`, else `APP_ENV`, else `production` | Stage label shown in NoPanic. |
| `enabledEnvironments` | `['production', 'prod', 'staging']` | Stages in which anything is sent. `prod` is the production stage of Symfony. |
| `applicationVersion` | `NOPANIC_APP_VERSION` | Version or commit of your application. |
| `applicationPath` | Root of the Composer project | Base path. Frames below it (outside `vendor`) are application frames and get a code snippet, and file paths are shown relative to it. Also where `composer.lock` and `package-lock.json` are read for the security sync. |
| `sendUser` | `true` | Include the user you set with `NoPanic::user()`. |
| `sendRequestBody` | `false` | Include the request body (form fields or JSON, up to 64 KB). |
| `censor` | see below | Field names whose values are replaced before sending. |
| `censorHeaders` | see below | Header names whose values are replaced before sending. |
| `maxEvents` | `50` | Number of events kept in the trail. |
| `maxFrames` | `50` | Number of stack frames sent. |
| `snippetLines` | `10` | Lines of code shown around an application frame. |
| `timeoutSeconds` | `2` | Timeout for sending a report, as a whole number. The connection timeout is 1 second. |
| `reportsPerErrorPerMinute` | `3` | Local limit per distinct error. Extra occurrences are counted, not sent. |
| `errorLevels` | `E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_NOTICE & ~E_USER_NOTICE` | PHP error levels that are reported. |
| `ignore` | `[]` | Exception classes (and their subclasses) that are not reported. |
| `notifier` | `null` | Name of a package built on top of this one. See [Building on this package](#building-on-this-package). |
| `clientVersion` | `null` | Version of this package to report, for a copy bundled without Composer metadata. By default it is read from Composer. |
| `framework` | `php` | Framework name shown in NoPanic. |
| `frameworkVersion` | `null` | Framework version shown in NoPanic. |

Options of the wrong type are ignored and the default is used.

### Rate limiting

Each distinct error (class, file and line) is sent at most `reportsPerErrorPerMinute` times per minute. The counters live in APCu when it is available, otherwise in files in the system temp directory, and in memory when that directory cannot be written. The number of occurrences that were not sent is attached to the next report that does go out. A `429` response with a `Retry-After` header pauses sending for that many seconds (at most an hour). When NoPanic cannot be reached or does not answer in time, the process sends no further reports and sending pauses for a minute, so an unreachable endpoint delays a request or command at most once and the requests during the outage are not delayed at all. Reports that come in while sending is paused are not sent.

A report that is larger than 900000 bytes first loses its events, then the request body, and is not sent when it is still too large.

## What is sent

* The exception class, message and stack trace with code snippets of your own code.
* For web requests: the method, URL without query string, query parameters, headers, client IP, and the body when `sendRequestBody` is on. The entry point is `METHOD /path`, where numeric and UUID path segments are replaced with `{id}`.
* For the command line: the arguments, with the value of sensitive options such as `--token=...` and `--token ...` replaced. The entry point is the script and its first argument.
* The user, when you set one and `sendUser` is on.
* The events trail (see below).
* PHP version, SAPI, operating system and memory limit.
* Application version, stage, framework, and the notifier.

Values that you pass to `NoPanic::context()`, `NoPanic::user()` and `NoPanic::event()` are sent as you give them, they are not censored. Do not put secrets in them. Strings in events are cut off at 2000 characters.

## Censoring

By default the values of these fields are replaced with `[censored]`, at any depth of the query and body:

`password`, `password_confirmation`, `current_password`, `token`, `api_key`, `secret`, `credit_card`, `card_number`, `cvc`, `cvv`, `pin`, `otp`, `iban`, `bsn`, `ssn`, `signature`

and these headers:

`authorization`, `cookie`, `set-cookie`, `x-csrf-token`, `x-xsrf-token`, `x-nopanic-key`, `proxy-authorization`, `x-api-key`, `x-auth-token`, `x-auth-key`

Matching ignores case. A name is also censored when it contains `password`, `passwd`, `pwd`, `token`, `secret`, `apikey`, `api_key`, `private_key` or `credential`, so `api_token` and `client_secret` need no entry. Setting `censor` or `censorHeaders` replaces the list, so repeat the defaults you want to keep:

```php
NoPanic\Client\NoPanic::init([
    'censor' => ['password', 'token', 'social_security_number'],
]);
```

The `php-auth-user`, `php-auth-pw` and `php-auth-digest` headers are always removed, and the query string of the `Referer` header is cut off. The request body is not sent unless you turn on `sendRequestBody`.

## Reporting manually

```php
use NoPanic\Client\NoPanic;

try {
    $gateway->charge($order);
} catch (PaymentFailed $exception) {
    NoPanic::report($exception);

    // Send right now instead of at shutdown.
    NoPanic::report($exception, true);
}
```

### Context, user and events

```php
NoPanic::context('order', ['id' => $order->id, 'total' => $order->total]);

NoPanic::user(['id' => $user->id, 'email' => $user->email]);

NoPanic::event('query', ['sql' => 'select * from orders where id = ?']);

NoPanic::entryPoint('job', 'SendInvoice', App\Jobs\SendInvoice::class);
```

* `context($group, $values)` adds attributes under a group name. Calling it again for the same group merges the values.
* `user($user)` sets the user. Nothing is stored when `sendUser` is `false`.
* `event($type, $data)` adds an entry to the trail of events that led to an error. The trail keeps the last `maxEvents` entries.
* `entryPoint($type, $identifier, $handler)` overrides what NoPanic shows as the place where the error started, for example for a job or a custom command.

These calls keep their values for the rest of the process. There is no reset method, so in a long-running worker the values of one request stay around for the next.

Every method does nothing when `init()` has not been called, and none of them throws.

### Changing or dropping a report

`beforeSend` receives the payload array just before it is sent. Return the changed payload, or `null` to drop the report. It lives on the client:

```php
$client = NoPanic\Client\NoPanic::init();

$client->beforeSend(function (array $payload): ?array {
    if (str_contains($payload['message'] ?? '', 'timeout')) {
        return null;
    }

    return $payload;
});
```

A callback that throws drops the report. Use the `ignore` option to skip whole exception classes.

### Logging with PSR-3

`Psr3Logger` implements `Psr\Log\LoggerInterface` and records each log line (level and message) in the events trail, so the next report shows what was logged before the error. Context values are only used to fill `{placeholders}`, after censoring, and are not sent. It works with psr/log 1, 2 and 3. Install `psr/log` yourself, it is not a requirement of this package.

```php
use NoPanic\Client\Integrations\Psr3Logger;

$client = NoPanic\Client\NoPanic::init();
$logger = new Psr3Logger($client);

$logger->warning('Payment for order {order} was declined', ['order' => 4711]);
```

The logger only records. It does not write the line anywhere, so use it next to your own logger, for example as a second handler in the logging layer of your application.

## Command line

```bash
vendor/bin/nopanic test
vendor/bin/nopanic deploy [--version=VERSION] [--commit=SHA]
vendor/bin/nopanic security-sync [--force]
```

Every command accepts `--key=KEY`. The key comes from `--key`, then `NOPANIC_KEY`, then a `nopanic.php` in the current directory that returns an array of the options above:

```php
<?php

return [
    'key' => 'np_your_key_here',
    'stage' => 'production',
];
```

The environment variables `NOPANIC_KEY`, `NOPANIC_ENDPOINT`, `NOPANIC_STAGE`, `APP_ENV` and `NOPANIC_APP_VERSION` win over the same value in `nopanic.php`. Commands exit with a failure code when NoPanic cannot be reached or rejects the request, and exit successfully with an explanation when the package is not active.

### Deploys

Record a deploy in your deploy script, so NoPanic can tell which release an error belongs to:

```bash
vendor/bin/nopanic deploy
```

The version comes from `--version`, then the `applicationVersion` option (`NOPANIC_APP_VERSION`), then `git rev-parse --short HEAD`. The commit comes from `--commit`, then `git rev-parse HEAD`. Git runs in the current directory. Pass `--version` and `--commit` when git is not available:

```bash
vendor/bin/nopanic deploy --version=1.4.2 --commit="$GIT_COMMIT"
```

Set `NOPANIC_APP_VERSION` to the same version so reports carry it too. Like cron, a deploy script does not run with the environment of your web server, so set `NOPANIC_KEY` (and `NOPANIC_APP_VERSION`) in the script or put them in `nopanic.php`:

```bash
NOPANIC_KEY=np_your_key_here vendor/bin/nopanic deploy
```

### Security sync

NoPanic can check your dependencies against known vulnerabilities. Run this daily from cron, and optionally after a deploy:

```cron
0 3 * * * cd /var/www/app && NOPANIC_KEY=np_your_key_here vendor/bin/nopanic security-sync
```

Cron does not inherit the environment of your web server, so pass `NOPANIC_KEY` on the crontab line as above, or put the key in a `nopanic.php` in the directory the command runs in.

It sends the names and versions of the production packages from `composer.lock` and, when it exists, all packages from `package-lock.json` with the dev dependencies flagged (both files are read from `applicationPath`), plus the stage, PHP version, framework and application version. Nothing else leaves your server: no source code and no environment variables. It only sends when something changed since the last run or when the last run was more than 24 hours ago. Use `--force` to send regardless.

## Building on this package

Framework and platform packages can add context and change how the package behaves, without forking it.

**Identify your package.** `notifier` is shown as `your/package 1.2.0 (nopanic/php 0.1.0)`. `framework` and `frameworkVersion` name the platform.

```php
$client = NoPanic\Client\NoPanic::init([
    'notifier' => 'acme/nopanic-symfony 1.2.0',
    'framework' => 'symfony',
    'frameworkVersion' => '7.1',
]);
```

A copy of this package that is bundled inside your package, for example with a prefixed namespace, cannot find its own version through Composer. Pass it as `clientVersion` (`'clientVersion' => '0.1.0'`) and the notifier shows that version.

**Application frames.** By default a frame is part of the application when it lies in `applicationPath` and not in `vendor`. Replace that rule with a callable that receives the absolute file path:

```php
$client->applicationFrames(fn (string $path): bool => str_starts_with($path, '/srv/app/src'));
```

**Context providers.** Implement `NoPanic\Client\Contracts\ContextProvider`. `provide()` runs for every report and returns any of `attributes` (groups of values), `entry_point` and `user`. A provider that throws or returns the wrong shape is skipped.

```php
use NoPanic\Client\Contracts\ContextProvider;

final class RouteContext implements ContextProvider
{
    public function provide(): array
    {
        return [
            'attributes' => ['route' => ['name' => current_route_name()]],
            'entry_point' => ['type' => 'web', 'identifier' => 'GET /orders/{id}', 'handler' => 'OrderController', 'url' => null],
        ];
    }
}

$client->addContextProvider(new RouteContext);
```

Providers run after the built-in ones (environment, request, command) and override what they set. Values you set with `NoPanic::context()`, `user()` and `entryPoint()` win over providers.

**Store and Sender.** `Contracts\Store` (`get`, `put`, `increment`, `pull`) holds the rate limit counters and the pause after a `429` or a network failure. `Contracts\Sender` posts a body and returns a `Transport\Response`, or `null` on a network failure, and must never throw. Both can be passed to the `Client` constructor, which `NoPanic::init()` does not do for you:

```php
$client = new NoPanic\Client\Client(NoPanic\Client\Config::fromArray($options), $sender, $store);
```

A client that you construct yourself is not registered in `NoPanic`, so call `report()`, `context()` and the other methods on that instance. To catch uncaught errors with it, call `NoPanic\Client\Handlers\ErrorHandlers::register($client)`.

### Platforms with their own fatal handler

Some platforms register a fatal error handler before NoPanic is loaded, such as WordPress and Magento. That handler runs first at shutdown, and it often ends the process (to show an error page or redirect) so that NoPanic's shutdown function never runs. The fatal error, and any report that was still waiting to be sent, would then be lost.

Hand the error to NoPanic from inside that handler, before it shows anything:

```php
NoPanic\Client\Handlers\ErrorHandlers::handleFatal(error_get_last());
```

`handleFatal()` reports the fatal error right away, unless it is not fatal or was already reported (such as a rethrown uncaught exception). Either way it sends the reports that were still waiting, such as an `E_USER_ERROR` or a handled exception you reported earlier in the request. When NoPanic's own shutdown function runs afterwards, it sends neither again. It never throws.

## License

MIT. See `LICENSE`.
