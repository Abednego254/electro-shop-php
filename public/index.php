<?php
// Front controller. Run with:  php -S 127.0.0.1:8000 -t public public/index.php

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';

if (strpos($path, '/api/') !== 0) {
    if (PHP_SAPI === 'cli-server' && $path !== '/' && is_file(__DIR__ . $path)) {
        return false; // let the built-in server send the static file
    }
    if ($path === '/' || $path === '/index.php') {
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/index.html');
    } else {
        http_response_code(404);
        echo 'Not found';
    }
    return true;
}

require __DIR__ . '/../src/bootstrap.php';
handle_request($_SERVER['REQUEST_METHOD'], substr($path, 4));
return true;
