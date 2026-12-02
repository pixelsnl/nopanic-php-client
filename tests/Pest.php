<?php

pest()->beforeEach(function () {
    foreach (['NOPANIC_KEY', 'NOPANIC_ENDPOINT', 'NOPANIC_STAGE', 'NOPANIC_APP_VERSION', 'APP_ENV'] as $name) {
        putenv($name);
    }
})->in('Unit', 'Feature');
