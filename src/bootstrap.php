<?php
require __DIR__ . '/db.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/models.php';
require __DIR__ . '/services.php';
require __DIR__ . '/routes/auth.php';
require __DIR__ . '/routes/products.php';
require __DIR__ . '/routes/sales.php';
require __DIR__ . '/routes/reports.php';
require __DIR__ . '/routes/staff.php';

ini_set('display_errors', PHP_SAPI === 'cli' ? 'stderr' : '0'); // never put errors into a JSON reply

function handle_request(string $method, string $path): void
{
    // [method, pattern, handler, who: null = anyone, 'any' = signed in, 'owner']
    $routes = [
        ['POST', '/auth/login', 'auth_login', null],
        ['GET', '/auth/me', 'auth_me', 'any'],
        ['GET', '/products', 'products_list', 'any'],
        ['POST', '/products', 'products_create', 'owner'],
        ['GET', '/products/movements', 'products_movements', 'owner'],
        ['PUT', '/products/(\d+)', 'products_update', 'owner'],
        ['POST', '/products/(\d+)/restock', 'products_restock', 'owner'],
        ['POST', '/products/(\d+)/adjust', 'products_adjust', 'owner'],
        ['GET', '/sales', 'sales_list', 'any'],
        ['POST', '/sales', 'sales_create', 'any'],
        ['GET', '/sales/(\d+)', 'sales_get', 'any'],
        ['POST', '/sales/(\d+)/void', 'sales_void', 'owner'],
        ['GET', '/reports/summary', 'reports_summary', 'owner'],
        ['GET', '/reports/audit', 'reports_audit', 'owner'],
        ['GET', '/staff', 'staff_list', 'owner'],
        ['POST', '/staff', 'staff_create', 'owner'],
        ['PUT', '/staff/(\d+)', 'staff_update', 'owner'],
    ];

    try {
        $known = false;
        foreach ($routes as [$verb, $pattern, $handler, $who]) {
            if (!preg_match("#^$pattern$#", $path, $m)) {
                continue;
            }
            $known = true;
            if ($verb !== $method) {
                continue;
            }
            $user = $who === null ? null : require_user($who);
            $args = array_map('intval', array_slice($m, 1));
            [$body, $status] = $handler($user, ...$args) + [1 => 200];
            respond($body, $status);
            return;
        }
        respond(['error' => $known ? 'Method not allowed' : 'Not found'], $known ? 405 : 404);
    } catch (ApiError $e) {
        rollback();
        respond(['error' => $e->getMessage()], $e->getCode());
    } catch (Throwable $e) {
        rollback();
        error_log((string) $e);
        respond(['error' => 'Something went wrong on the server'], 500);
    }
}

function respond($body, int $status): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
