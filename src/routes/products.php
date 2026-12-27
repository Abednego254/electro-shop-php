<?php

function find_product(int $id): array
{
    $product = row('SELECT * FROM products WHERE id = ?', [$id]);
    if (!$product) {
        throw new ApiError('Product not found', 404);
    }
    return $product;
}

function products_list(array $user): array
{
    $owner = $user['role'] === 'owner';
    $where = ($owner && arg('include_inactive') !== '') ? '' : 'WHERE is_active = 1';
    $rows = query("SELECT * FROM products $where ORDER BY category, name")->fetchAll();
    return [array_map(fn($p) => product_json($p, $owner), $rows)];
}

function products_create(array $user): array
{
    $data = input();
    return transaction(function () use ($user, $data) {
        $sku = strtoupper(text($data['sku'] ?? null, 'SKU', true, 40));
        if (row('SELECT 1 FROM products WHERE sku = ?', [$sku])) {
            throw new ApiError("SKU $sku already exists", 409);
        }
        $sell = money($data['sell_price'] ?? null, 'Selling price');
        $floor = array_key_exists('min_price', $data) ? money($data['min_price'], 'Lowest price') : $sell;
        if ($floor > $sell) {
            throw new ApiError('The lowest price cannot be above the selling price');
        }
        $name = text($data['name'] ?? null, 'Name', true, 160);
        $id = insert('products', [
            'sku' => $sku,
            'name' => $name,
            'category' => text($data['category'] ?? null, 'Category', false, 60) ?? 'General',
            'buy_price' => money($data['buy_price'] ?? 0, 'Buying price'),
            'sell_price' => $sell,
            'min_price' => $floor,
            'reorder_level' => whole($data['reorder_level'] ?? 3, 'Reorder level'),
            'tracks_serial' => (int) !empty($data['tracks_serial']),
            'warranty_months' => whole($data['warranty_months'] ?? 0, 'Warranty months'),
        ]);
        $opening = whole($data['stock'] ?? 0, 'Opening stock');
        if ($opening) {
            move_stock($user, $id, $opening, 'restock', null, 'Opening stock');
        }
        audit($user, 'product.create', 'product', $id, ['sku' => $sku, 'name' => $name, 'sell_price' => shillings($sell)]);
        return [product_json(find_product($id), true), 201];
    });
}

function products_update(array $user, int $id): array
{
    $data = input();
    return transaction(function () use ($user, $id, $data) {
        $product = find_product($id);
        $before = product_json($product, true);
        $new = [];
        if (array_key_exists('name', $data)) {
            $new['name'] = text($data['name'], 'Name', true, 160);
        }
        if (array_key_exists('category', $data)) {
            $new['category'] = text($data['category'], 'Category', false, 60) ?? 'General';
        }
        foreach (['buy_price' => 'Buying price', 'sell_price' => 'Selling price', 'min_price' => 'Lowest price'] as $key => $label) {
            if (array_key_exists($key, $data)) {
                $new[$key] = money($data[$key], $label);
            }
        }
        if (($new['min_price'] ?? $product['min_price']) > ($new['sell_price'] ?? $product['sell_price'])) {
            throw new ApiError('The lowest price cannot be above the selling price');
        }
        foreach (['reorder_level' => 'Reorder level', 'warranty_months' => 'Warranty months'] as $key => $label) {
            if (array_key_exists($key, $data)) {
                $new[$key] = whole($data[$key], $label);
            }
        }
        foreach (['tracks_serial', 'is_active'] as $key) {
            if (array_key_exists($key, $data)) {
                $new[$key] = (int) !empty($data[$key]);
            }
        }
        if ($new) {
            update_row('products', $id, $new);
        }
        $after = product_json(find_product($id), true);
        $changes = [];
        foreach ($after as $key => $value) {
            if ($before[$key] !== $value) {
                $changes[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }
        if ($changes) {
            audit($user, 'product.update', 'product', $id, ['name' => $after['name'], 'changes' => $changes]);
        }
        return [$after];
    });
}

function products_restock(array $user, int $id): array
{
    $data = input();
    return transaction(function () use ($user, $id, $data) {
        $product = find_product($id);
        $qty = whole($data['quantity'] ?? null, 'Quantity', 1);
        $note = text($data['note'] ?? null, 'Note', false);
        $detail = ['product' => $product['name'], 'quantity' => $qty, 'note' => $note];

        if (($data['buy_price'] ?? '') !== '') {
            $cost = money($data['buy_price'], 'Buying price');
            if ($cost !== (int) $product['buy_price']) {
                $detail['buy_price'] = ['from' => shillings($product['buy_price']), 'to' => shillings($cost)];
                update_row('products', $id, ['buy_price' => $cost]);
            }
        }
        move_stock($user, $id, $qty, 'restock', null, $note);
        audit($user, 'stock.restock', 'product', $id, $detail);
        return [product_json(find_product($id), true)];
    });
}

function products_adjust(array $user, int $id): array
{
    $data = input();
    return transaction(function () use ($user, $id, $data) {
        $product = find_product($id);
        $counted = whole($data['new_stock'] ?? null, 'Counted stock');
        $reason = text($data['reason'] ?? null, 'A reason for the adjustment', true, 255, 3);
        $change = $counted - $product['stock'];
        if ($change === 0) {
            throw new ApiError('The counted stock matches the system. Nothing to adjust.');
        }
        move_stock($user, $id, $change, 'adjustment', null, $reason);
        audit($user, 'stock.adjust', 'product', $id, ['product' => $product['name'], 'change' => $change, 'reason' => $reason]);
        return [product_json(find_product($id), true)];
    });
}

function products_movements(): array
{
    $where = '';
    $params = [];
    if (arg('product_id') !== '') {
        $where = 'WHERE m.product_id = ?';
        $params[] = whole(arg('product_id'), 'Product', 1);
    }
    $rows = query(
        "SELECT m.*, p.name AS product, u.full_name AS user FROM stock_movements m
         JOIN products p ON p.id = m.product_id JOIN users u ON u.id = m.user_id
         $where ORDER BY m.id DESC LIMIT 300",
        $params
    )->fetchAll();
    return [array_map(fn($m) => [
        'id' => (int) $m['id'],
        'product_id' => (int) $m['product_id'],
        'product' => $m['product'],
        'change' => (int) $m['change'],
        'balance_after' => (int) $m['balance_after'],
        'reason' => $m['reason'],
        'reference' => $m['reference'],
        'note' => $m['note'],
        'user' => $m['user'],
        'created_at' => iso($m['created_at']),
    ], $rows)];
}
