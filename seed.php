<?php
// Fills the database with demo data:  php seed.php --reset

require __DIR__ . '/src/bootstrap.php';

// sku, name, category, buy, sell, lowest, opening stock, reorder, serial, warranty months
const PRODUCTS = [
    ['TV-43S', 'Hisense 43" Smart TV', 'Television', 24500, 29500, 27500, 6, 2, 1, 12],
    ['TV-32D', 'Vitron 32" Digital TV', 'Television', 11800, 14500, 13500, 8, 2, 1, 12],
    ['FR-200', 'Ramtons 200L Fridge', 'Appliances', 21000, 26500, 24500, 4, 2, 1, 12],
    ['MW-20L', 'Microwave Oven 20L', 'Appliances', 6200, 8500, 7600, 7, 2, 1, 12],
    ['BL-15', 'Blender 1.5L', 'Kitchen', 1450, 2300, 1900, 12, 4, 0, 6],
    ['KT-18', 'Electric Kettle 1.8L', 'Kitchen', 780, 1350, 1100, 15, 5, 0, 6],
    ['IR-DRY', 'Dry Iron Box', 'Kitchen', 620, 1100, 900, 14, 4, 0, 6],
    ['RC-18', 'Rice Cooker 1.8L', 'Kitchen', 2300, 3400, 2900, 9, 3, 0, 6],
    ['LED-9W', 'LED Bulb 9W (Pack of 4)', 'Lighting', 280, 520, 450, 40, 10, 0, 0],
    ['EXT-5', '5-Way Extension Cable 3m', 'Electrical', 360, 650, 550, 30, 8, 0, 0],
    ['SKT-13', '13A Double Socket', 'Electrical', 140, 280, 240, 50, 12, 0, 0],
    ['SOL-100', '100W Solar Panel', 'Solar', 6800, 9200, 8400, 8, 3, 1, 24],
    ['BAT-100', '100Ah Deep Cycle Battery', 'Solar', 13500, 17500, 16000, 5, 2, 1, 12],
    ['CCTV-4', 'CCTV 4-Camera Kit', 'Security', 14500, 19500, 17500, 5, 2, 1, 12],
    ['RTR-AC', 'Dual-Band Wi-Fi Router', 'Networking', 2100, 3200, 2800, 10, 3, 1, 12],
    ['CHG-FAST', 'Fast Phone Charger 25W', 'Accessories', 350, 750, 600, 25, 8, 0, 3],
];

const STAFF = [
    ['owner', 'Mama Wanjiru', 'owner', 'owner123'],
    ['brian', 'Brian Otieno', 'employee', 'brian123'],
    ['faith', 'Faith Mwende', 'employee', 'faith123'],
];

if (in_array('--reset', $argv, true)) {
    transaction(function () {
        foreach (['audit_log', 'stock_movements', 'sale_items', 'sales', 'products', 'users', 'sqlite_sequence'] as $table) {
            query("DELETE FROM $table");
        }
    });
} elseif (row('SELECT 1 FROM users')) {
    exit("The database already has data. Use --reset to start over.\n");
}

mt_srand(7);
$start = utcnow()->modify('-6 days -2 hours');

[$users, $products] = transaction(function () use ($start) {
    $users = [];
    foreach (STAFF as [$username, $name, $role, $password]) {
        $id = insert('users', ['username' => $username, 'full_name' => $name, 'role' => $role,
                               'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
        $users[$username] = ['id' => $id, 'role' => $role];
    }
    $products = [];
    foreach (PRODUCTS as [$sku, $name, $category, $buy, $sell, $floor, $stock, $reorder, $serial, $warranty]) {
        $id = insert('products', ['sku' => $sku, 'name' => $name, 'category' => $category, 'buy_price' => $buy * 100,
                                  'sell_price' => $sell * 100, 'min_price' => $floor * 100, 'reorder_level' => $reorder,
                                  'tracks_serial' => $serial, 'warranty_months' => $warranty]);
        move_stock($users['owner'], $id, $stock * 3, 'restock', null, 'Opening stock', $start);
        $products[] = ['id' => $id, 'sku' => $sku, 'sell' => $sell, 'floor' => $floor, 'serial' => $serial];
    }
    audit($users['owner'], 'product.create', 'product', null, ['count' => count($products), 'note' => 'Demo catalogue'], $start);
    return [$users, $products];
});

$pick = fn(array $list) => $list[mt_rand(0, count($list) - 1)];
$serialNo = 1000;
$sold = [];
for ($day = 0; $day < 7; $day++) {
    for ($n = mt_rand(4, 7); $n > 0; $n--) {
        $when = $start->modify(sprintf('+%d days +%d hours +%d minutes', $day, mt_rand(1, 9), mt_rand(0, 59)));
        if ($when > utcnow()) {
            continue;
        }
        $seller = $users[$pick(['brian', 'faith'])];
        $lines = [];
        foreach ((array) array_rand($products, mt_rand(1, 3)) as $key) {
            $p = $products[$key];
            $line = ['product_id' => $p['id'], 'quantity' => $p['serial'] ? 1 : mt_rand(1, 3)];
            if ($p['serial']) {
                $line['serial_number'] = $p['sku'] . '-' . (++$serialNo);
            }
            if (mt_rand(1, 100) <= 18) {
                $line['unit_price'] = (int) round(mt_rand($p['floor'], $p['sell'] - 10) / 10) * 10;
                $line['price_reason'] = $pick(['Regular customer', 'Bought two items', 'Matched competitor price']);
            }
            $lines[] = $line;
        }
        $method = $pick(['cash', 'mpesa', 'mpesa', 'card']);
        $payload = ['payment_method' => $method, 'items' => $lines];
        if ($method === 'mpesa') {
            $payload['mpesa_ref'] = 'S' . strtoupper(bin2hex(random_bytes(5)));
        }
        try {
            $sold[] = (int) create_sale($seller, $payload, $when)['id'];
        } catch (ApiError $e) {
            echo "skipped a demo sale: {$e->getMessage()}\n";
        }
    }
}
if ($sold) {
    void_sale($users['owner'], $sold[intdiv(count($sold), 2)], 'Customer returned the items the same day');
}

echo 'Seeded ' . count($products) . ' products and ' . count($sold) . " sales.\n";
echo "Logins:  owner/owner123   brian/brian123   faith/faith123\n";
