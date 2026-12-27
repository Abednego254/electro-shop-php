<?php
// Turn database rows into the JSON shapes the browser expects.

function user_json(array $u): array
{
    return [
        'id' => (int) $u['id'],
        'username' => $u['username'],
        'full_name' => $u['full_name'],
        'role' => $u['role'],
        'is_active' => (bool) $u['is_active'],
    ];
}

function product_json(array $p, bool $cost = false): array
{
    $d = [
        'id' => (int) $p['id'],
        'sku' => $p['sku'],
        'name' => $p['name'],
        'category' => $p['category'],
        'sell_price' => shillings($p['sell_price']),
        'stock' => (int) $p['stock'],
        'reorder_level' => (int) $p['reorder_level'],
        'low_stock' => $p['stock'] <= $p['reorder_level'],
        'tracks_serial' => (bool) $p['tracks_serial'],
        'warranty_months' => (int) $p['warranty_months'],
        'is_active' => (bool) $p['is_active'],
    ];
    if ($cost) {
        $d['buy_price'] = shillings($p['buy_price']);
        $d['min_price'] = shillings($p['min_price']);
    }
    return $d;
}

function sale_json(array $s, bool $cost = false): array
{
    $flagged = false;
    $items = [];
    foreach (query('SELECT * FROM sale_items WHERE sale_id = ? ORDER BY id', [$s['id']]) as $i) {
        $changed = $i['unit_price'] != $i['list_price'];
        $flagged = $flagged || $changed;
        $item = [
            'product_id' => (int) $i['product_id'],
            'product_name' => $i['product_name'],
            'quantity' => (int) $i['quantity'],
            'list_price' => shillings($i['list_price']),
            'unit_price' => shillings($i['unit_price']),
            'line_total' => shillings($i['unit_price'] * $i['quantity']),
            'price_changed' => $changed,
            'price_reason' => $i['price_reason'],
            'serial_number' => $i['serial_number'],
        ];
        if ($cost) {
            $item['buy_price'] = shillings($i['buy_price']);
        }
        $items[] = $item;
    }
    return [
        'id' => (int) $s['id'],
        'receipt_no' => $s['receipt_no'],
        'seller_id' => (int) $s['seller_id'],
        'seller' => user_name($s['seller_id']),
        'payment_method' => $s['payment_method'],
        'mpesa_ref' => $s['mpesa_ref'],
        'customer_name' => $s['customer_name'],
        'customer_phone' => $s['customer_phone'],
        'total' => shillings($s['total']),
        'status' => $s['status'],
        'void_reason' => $s['void_reason'],
        'voided_by' => $s['voided_by_id'] ? user_name($s['voided_by_id']) : null,
        'voided_at' => iso($s['voided_at']),
        'created_at' => iso($s['created_at']),
        'flagged' => $flagged,
        'items' => $items,
    ];
}

function user_name($id): ?string
{
    return row('SELECT full_name FROM users WHERE id = ?', [$id])['full_name'] ?? null;
}
