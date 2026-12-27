<?php
// Checks the shop rules end to end over HTTP against a throwaway database.
// Run from the project folder:  php tests/smoke_test.php   (with pdo_sqlite enabled, see README)

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shop-test-' . bin2hex(random_bytes(4));
mkdir($tmp);
putenv("SHOP_DATA=$tmp");
putenv('JWT_SECRET_KEY=test-secret-0123456789abcdef0123456789');

require "$root/src/bootstrap.php";
foreach ([['owner', 'owner'], ['brian', 'employee'], ['faith', 'employee']] as [$name, $role]) {
    insert('users', ['username' => $name, 'full_name' => ucfirst($name), 'role' => $role,
                     'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT)]);
}

$port = 8765;
$flags = [];
foreach (['extension_dir'] as $key) {
    $flags = ['-d', "$key=" . ini_get($key), '-d', 'extension=pdo_sqlite'];
}
$server = proc_open(
    array_merge([PHP_BINARY], $flags, ['-S', "127.0.0.1:$port", '-t', "$root/public", "$root/public/index.php"]),
    [1 => ['file', "$tmp/out.log", 'w'], 2 => ['file', "$tmp/server.log", 'w']],
    $pipes
);
register_shutdown_function(function () use ($server, $tmp) {
    proc_terminate($server);
    proc_close($server);
    foreach (glob("$tmp/*") as $file) {
        @unlink($file);
    }
    @rmdir($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

$passed = 0;
function check(string $name, $condition, $extra = null): void
{
    global $passed;
    if (!$condition) {
        echo "FAIL  $name " . json_encode($extra) . "\n";
        exit(1);
    }
    $passed++;
    echo "ok    $name\n";
}

function call(string $method, string $path, ?string $token = null, ?array $body = null): array
{
    global $port;
    $headers = "Content-Type: application/json\r\n" . ($token ? "Authorization: Bearer $token\r\n" : '');
    $context = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'ignore_errors' => true,
        'content' => $body === null ? '' : json_encode($body)]]);
    $reply = file_get_contents("http://127.0.0.1:$port$path", false, $context);
    preg_match('/\s(\d{3})\s?/', $http_response_header[0], $m);
    return [(int) $m[1], json_decode($reply, true)];
}

function login(string $username): string
{
    return call('POST', '/api/auth/login', null, ['username' => $username, 'password' => 'pass1234'])[1]['access_token'];
}

function sale(string $token, array $items): array
{
    return call('POST', '/api/sales', $token, ['payment_method' => 'cash', 'items' => $items]);
}

function stock_of(int $id): int
{
    global $owner;
    return array_column(call('GET', '/api/products', $owner)[1], 'stock', 'id')[$id];
}

check('wrong password is refused', call('POST', '/api/auth/login', null, ['username' => 'brian', 'password' => 'nope'])[0] === 401);
check('no token is refused', call('GET', '/api/products')[0] === 401);

[$owner, $brian, $faith] = [login('owner'), login('brian'), login('faith')];

check('a tampered token is refused', call('GET', '/api/products', $owner . 'x')[0] === 401);
check('employee cannot add a product', call('POST', '/api/products', $brian, ['sku' => 'X', 'name' => 'X', 'sell_price' => 100])[0] === 403);

[$status, $tv] = call('POST', '/api/products', $owner, ['sku' => 'tv-1', 'name' => 'TV 43', 'buy_price' => 20000, 'sell_price' => 30000, 'min_price' => 28000, 'stock' => 5, 'tracks_serial' => true]);
check('owner adds a serial-tracked product', $status === 201 && $tv['stock'] === 5, $tv);
[$status, $bulb] = call('POST', '/api/products', $owner, ['sku' => 'bulb', 'name' => 'Bulb', 'buy_price' => 300, 'sell_price' => 500, 'min_price' => 450, 'stock' => 10]);
check('owner adds a plain product', $status === 201);
$b = $bulb['id'];
$t = $tv['id'];

[$status, $list] = call('GET', '/api/products', $brian);
check('employee does not see buying prices', $status === 200 && !array_column($list, 'buy_price') && !array_column($list, 'min_price'));
check('owner sees buying prices', count(array_column(call('GET', '/api/products', $owner)[1], 'buy_price')) === 2);

[$status, $s1] = sale($brian, [['product_id' => $b, 'quantity' => 2]]);
check('sale at list price works', $status === 201 && $s1['total'] == 1000 && $s1['receipt_no'][0] === 'R' && !$s1['flagged'], $s1);
check('stock drops after a sale', stock_of($b) === 8);

check('changing the price needs a reason', sale($brian, [['product_id' => $b, 'unit_price' => 480]])[0] === 400);
[$status, $s2] = sale($brian, [['product_id' => $b, 'unit_price' => 480, 'price_reason' => 'regular customer']]);
check('price change with a reason is recorded and flagged', $status === 201 && $s2['flagged'] && $s2['items'][0]['list_price'] == 500 && $s2['items'][0]['unit_price'] == 480);
check('employee cannot go below the lowest price', sale($brian, [['product_id' => $b, 'unit_price' => 100, 'price_reason' => 'just because']])[0] === 403);
check('owner can go below the lowest price', sale($owner, [['product_id' => $b, 'unit_price' => 400, 'price_reason' => 'owner approved clearance']])[0] === 201);
check('cannot sell more than is in stock', sale($brian, [['product_id' => $b, 'quantity' => 999]])[0] === 409);

check('M-Pesa sale needs a code', call('POST', '/api/sales', $brian, ['payment_method' => 'mpesa', 'items' => [['product_id' => $b]]])[0] === 400);
[$status, $m1] = call('POST', '/api/sales', $brian, ['payment_method' => 'mpesa', 'mpesa_ref' => 'slk4t9x2qa', 'items' => [['product_id' => $b]]]);
check('M-Pesa sale with a code works (code upper-cased)', $status === 201 && $m1['mpesa_ref'] === 'SLK4T9X2QA');
check('the same M-Pesa code cannot be reused', call('POST', '/api/sales', $faith, ['payment_method' => 'mpesa', 'mpesa_ref' => 'SLK4T9X2QA', 'items' => [['product_id' => $b]]])[0] === 409);

check('serial product needs a serial number', sale($brian, [['product_id' => $t]])[0] === 400);
[$status, $t1] = sale($brian, [['product_id' => $t, 'serial_number' => 'sn-001']]);
check('serial product sells with a serial', $status === 201 && $t1['items'][0]['serial_number'] === 'SN-001');
check('a serial number can only be sold once', sale($faith, [['product_id' => $t, 'serial_number' => 'SN-001']])[0] === 409);
$before = stock_of($t);
check('the same serial twice in one sale is refused', sale($faith, [['product_id' => $t, 'serial_number' => 'SN-002'], ['product_id' => $t, 'serial_number' => 'SN-002']])[0] === 409);
check('a refused sale changes nothing', stock_of($t) === $before);

[$status, $mine] = call('GET', '/api/sales', $faith);
check('an employee only sees their own sales', $status === 200 && !array_diff(array_column($mine, 'seller'), ['Faith']));
check('the owner sees every sale', count(array_unique(array_column(call('GET', '/api/sales', $owner)[1], 'seller'))) >= 2);
check("an employee cannot open someone else's receipt", call('GET', "/api/sales/{$s1['id']}", $faith)[0] === 404);
check('employee cannot read reports', call('GET', '/api/reports/summary', $brian)[0] === 403);
check('employee cannot read the audit log', call('GET', '/api/reports/audit', $brian)[0] === 403);
check('employee cannot void', call('POST', "/api/sales/{$s2['id']}/void", $brian, ['reason' => 'oops'])[0] === 403);

$before = stock_of($t);
check('voiding needs a reason', call('POST', "/api/sales/{$t1['id']}/void", $owner, [])[0] === 400);
[$status, $voided] = call('POST', "/api/sales/{$t1['id']}/void", $owner, ['reason' => 'customer returned it']);
check('owner voids a sale and stock comes back', $status === 200 && $voided['status'] === 'voided' && stock_of($t) === $before + 1);
check('a voided sale cannot be voided twice', call('POST', "/api/sales/{$t1['id']}/void", $owner, ['reason' => 'again'])[0] === 409);
check('a voided sale frees its serial number', sale($faith, [['product_id' => $t, 'serial_number' => 'SN-001']])[0] === 201);

[$status, $summary] = call('GET', '/api/reports/summary', $owner);
check('summary counts completed sales and flags', $status === 200 && $summary['flagged_count'] >= 2 && $summary['discount_given'] > 0, $summary);
check('summary breaks sales down by employee', !array_diff(['Brian', 'Faith', 'Owner'], array_column($summary['by_employee'], 'seller')));

[$status, $adjusted] = call('POST', "/api/products/$b/adjust", $owner, ['new_stock' => 3, 'reason' => 'two broken']);
check('owner can correct stock with a reason', $status === 200 && $adjusted['stock'] === 3);
check('employee cannot correct stock', call('POST', "/api/products/$b/adjust", $brian, ['new_stock' => 99, 'reason' => 'free'])[0] === 403);
[$status, $moves] = call('GET', "/api/products/movements?product_id=$b", $owner);
check('the stock ledger records every change with a name', $status === 200 && $moves && count(array_filter(array_column($moves, 'user'))) === count($moves));
check('ledger balances never go negative', min(array_column($moves, 'balance_after')) >= 0);
check('owner can restock', call('POST', "/api/products/$b/restock", $owner, ['quantity' => 4])[1]['stock'] === 7);

check('owner changes a price', call('PUT', "/api/products/$b", $owner, ['sell_price' => 600, 'min_price' => 500])[0] === 200);
$updates = array_values(array_filter(call('GET', '/api/reports/audit?action=product', $owner)[1], fn($a) => $a['action'] === 'product.update'));
check('the price change is in the audit log with old and new values', $updates && $updates[0]['detail']['changes']['sell_price']['from'] == 500 && $updates[0]['detail']['changes']['sell_price']['to'] == 600);
check('an old sale keeps its original price', call('GET', "/api/sales/{$s1['id']}", $owner)[1]['items'][0]['list_price'] == 500);

$ids = array_column(call('GET', '/api/staff', $owner)[1], 'id', 'username');
check('owner disables an employee', call('PUT', "/api/staff/{$ids['faith']}", $owner, ['is_active' => false])[0] === 200);
check("a disabled employee's token stops working at once", call('GET', '/api/products', $faith)[0] === 401);
check('a disabled employee cannot log in', call('POST', '/api/auth/login', null, ['username' => 'faith', 'password' => 'pass1234'])[0] === 403);
check('the last owner cannot be disabled', call('PUT', "/api/staff/{$ids['owner']}", $owner, ['is_active' => false])[0] === 400);
check('failed sign-ins are logged', count(call('GET', '/api/reports/audit?action=login.failed', $owner)[1]) >= 1);
check('the database file cannot be downloaded', call('GET', '/../data/shop.db')[0] === 404);

echo "\nAll $passed checks passed.\n";
