<?php

function reports_summary(): array
{
    [$start, $end] = local_range(arg('date_from'), arg('date_to'));
    $sales = query('SELECT * FROM sales WHERE created_at >= ? AND created_at < ? ORDER BY id', [$start, $end])->fetchAll();

    // all sums are in cents
    $revenue = $cost = $discount = $increase = $done = 0;
    $staff = $payments = $products = [];

    foreach ($sales as $sale) {
        $sid = (int) $sale['seller_id'];
        $staff[$sid] ??= ['seller_id' => $sid, 'seller' => user_name($sid), 'sales' => 0, 'revenue' => 0, 'profit' => 0,
                          'discount_given' => 0, 'flagged_sales' => 0, 'voided_sales' => 0];
        if ($sale['status'] === 'voided') {
            $staff[$sid]['voided_sales']++;
            continue;
        }
        $done++;
        $staff[$sid]['sales']++;
        $staff[$sid]['revenue'] += $sale['total'];
        $revenue += $sale['total'];
        $method = $sale['payment_method'];
        $payments[$method] ??= ['method' => $method, 'sales' => 0, 'revenue' => 0];
        $payments[$method]['sales']++;
        $payments[$method]['revenue'] += $sale['total'];

        $flagged = false;
        foreach (query('SELECT * FROM sale_items WHERE sale_id = ?', [$sale['id']]) as $item) {
            $itemCost = $item['buy_price'] * $item['quantity'];
            $sold = $item['unit_price'] * $item['quantity'];
            $diff = ($item['list_price'] - $item['unit_price']) * $item['quantity'];
            $flagged = $flagged || $diff != 0;
            $cost += $itemCost;
            $staff[$sid]['profit'] += $sold - $itemCost;
            if ($diff > 0) {
                $discount += $diff;
                $staff[$sid]['discount_given'] += $diff;
            } else {
                $increase -= $diff;
            }
            $name = $item['product_name'];
            $products[$name] ??= ['name' => (string) $name, 'quantity' => 0, 'revenue' => 0];
            $products[$name]['quantity'] += $item['quantity'];
            $products[$name]['revenue'] += $sold;
        }
        $staff[$sid]['flagged_sales'] += (int) $flagged;
    }

    $byRevenue = fn($a, $b) => $b['revenue'] <=> $a['revenue'];
    $inShillings = fn(array $rows, array $keys) => array_map(function ($r) use ($keys) {
        foreach ($keys as $k) {
            $r[$k] = shillings($r[$k]);
        }
        return $r;
    }, $rows);
    usort($staff, $byRevenue);
    usort($products, $byRevenue);
    $low = query('SELECT * FROM products WHERE is_active = 1 AND stock <= reorder_level ORDER BY stock')->fetchAll();

    return [[
        'from' => $start . 'Z',
        'to' => $end . 'Z',
        'sales_count' => $done,
        'voided_count' => count($sales) - $done,
        'revenue' => shillings($revenue),
        'profit' => shillings($revenue - $cost),
        'discount_given' => shillings($discount),
        'price_increase' => shillings($increase),
        'flagged_count' => array_sum(array_column($staff, 'flagged_sales')),
        'by_employee' => $inShillings($staff, ['revenue', 'profit', 'discount_given']),
        'by_payment' => $inShillings(array_values($payments), ['revenue']),
        'top_products' => $inShillings(array_slice($products, 0, 8), ['revenue']),
        'low_stock' => array_map(fn($p) => product_json($p, true), $low),
    ]];
}

function reports_audit(): array
{
    $where = [];
    $params = [];
    if (arg('action') !== '') {
        $where[] = 'a.action LIKE ?';
        $params[] = arg('action') . '%';
    }
    if (arg('user_id') !== '') {
        $where[] = 'a.user_id = ?';
        $params[] = whole(arg('user_id'), 'User', 1);
    }
    $sql = 'SELECT a.*, u.full_name AS user FROM audit_log a LEFT JOIN users u ON u.id = a.user_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY a.id DESC LIMIT 300';
    return [array_map(fn($r) => [
        'id' => (int) $r['id'],
        'user' => $r['user'],
        'action' => $r['action'],
        'entity' => $r['entity'],
        'entity_id' => $r['entity_id'] === null ? null : (int) $r['entity_id'],
        'detail' => $r['detail'] ? json_decode($r['detail']) : null,
        'created_at' => iso($r['created_at']),
    ], query($sql, $params)->fetchAll())];
}
