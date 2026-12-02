# Changelog

## Unreleased

* Report uncaught exceptions, PHP errors and fatal errors, chained to the handlers that were registered before.
* `NoPanic::init()`, `report()`, `context()`, `user()`, `event()` and `entryPoint()` for plain PHP applications.
* Stack traces with code snippets of application frames, a trail of events, and request or command context.
* Censoring of fields and headers, with the request body off by default.
* Local rate limiting per error, backed by APCu, files or memory.
* Sending with curl or a stream fallback, with short timeouts, a size limit and a pause after a 429 response.
* `beforeSend`, `ignore`, `applicationFrames` and `Psr3Logger` (psr/log 1, 2 and 3).
* `ContextProvider`, `Store` and `Sender` contracts, and `notifier`, `framework` and `frameworkVersion` options for framework packages.
* The `nopanic` CLI with `test`, `deploy` and `security-sync`.
