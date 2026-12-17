<?php
// Router for PHP's built-in server when it is started from outside webapp/public
// (e.g. `php -S 127.0.0.1:8123 -t webapp/public webapp/dev-router.php`).
chdir(__DIR__.'/public');

return require __DIR__.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
