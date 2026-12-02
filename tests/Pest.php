<?php

pest()->beforeEach(function () {
    foreach (['NOPANIC_KEY', 'NOPANIC_ENDPOINT', 'NOPANIC_STAGE', 'NOPANIC_APP_VERSION', 'APP_ENV'] as $name) {
        putenv($name);
        unset($_SERVER[$name], $_ENV[$name]);
    }
})->in('Unit', 'Feature');
