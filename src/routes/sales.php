<?php

function sales_create(array $user): array
{
    return [sale_json(create_sale($user, input()), $user['role'] === 'owner'), 201];
}

function sales_list(array $user): array
{
    $owner = $user['role'] === 'owner';
    $where = [];
    $params = [];

    if (!$owner) {
        $where[] = 'seller_id = ?';
        $params[] = $user['id'];
    } elseif (arg('seller_id') !== '') {
        $where[] = 'seller_id = ?';
        $params[] = whole(arg('seller_id'), 'Seller', 1);
    }
    if (arg('date_from') !== '' || arg('date_to') !== '') {
        [$start, $end] = local_range(arg('date_from'), arg('date_to'));
        $where[] = 'created_at >= ? AND created_at < ?';
        array_push($params, $start, $end);
    }
    if (in_array(arg('status'), ['completed', 'voided'], true)) {
        $where[] = 'status = ?';
        $params[] = arg('status');
    }
    if (arg('product_id') !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM sale_items i WHERE i.sale_id = sales.id AND i.product_id = ?)';
        $params[] = whole(arg('product_id'), 'Product', 1);
    }
    if (arg('flagged') !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM sale_items i WHERE i.sale_id = sales.id AND i.unit_price <> i.list_price)';
    }
    if (arg('q') !== '') {
        $term = strtoupper(trim(arg('q')));
        $where[] = '(receipt_no = ? OR mpesa_ref = ?)';
        array_push($params, $term, $term);
    }

    $sql = 'SELECT * FROM sales' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 300';
    return [array_map(fn($s) => sale_json($s, $owner), query($sql, $params)->fetchAll())];
}

function sales_get(array $user, int $id): array
{
    $owner = $user['role'] === 'owner';
    $sale = row('SELECT * FROM sales WHERE id = ?', [$id]);
    if (!$sale || (!$owner && $sale['seller_id'] != $user['id'])) {
        throw new ApiError('Sale not found', 404);
    }
    return [sale_json($sale, $owner)];
}

function sales_void(array $user, int $id): array
{
    return [sale_json(void_sale($user, $id, input()['reason'] ?? null), true)];
}
