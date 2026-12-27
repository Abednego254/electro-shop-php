<?php

const PAYMENT_METHODS = ['cash', 'mpesa', 'card'];

/** Validate and record a sale, take the stock, and write the audit trail, all in one transaction. */
function create_sale(array $user, array $data, ?DateTimeImmutable $at = null): array
{
    return transaction(function () use ($user, $data, $at) {
        $method = strtolower((string) text($data['payment_method'] ?? null, 'Payment method', false));
        if (!in_array($method, PAYMENT_METHODS, true)) {
            throw new ApiError('Choose a payment method: cash, M-Pesa or card');
        }

        $mpesaRef = null;
        if ($method === 'mpesa') {
            $mpesaRef = strtoupper(text($data['mpesa_ref'] ?? null, 'The M-Pesa transaction code', true, 30, 6));
            $used = row('SELECT receipt_no FROM sales WHERE mpesa_ref = ?', [$mpesaRef]);
            if ($used) {
                throw new ApiError("M-Pesa code $mpesaRef was already used on receipt {$used['receipt_no']}", 409);
            }
        }

        $lines = $data['items'] ?? [];
        if (!is_array($lines) || !$lines) {
            throw new ApiError('Add at least one item to the sale');
        }

        $taken = [];
        $serialsInCart = [];
        $items = [];
        $total = 0;

        foreach ($lines as $line) {
            $product = row('SELECT * FROM products WHERE id = ?', [whole($line['product_id'] ?? null, 'Product', 1)]);
            if (!$product || !$product['is_active']) {
                throw new ApiError('One of the products is no longer sold');
            }

            $id = (int) $product['id'];
            $qty = whole($line['quantity'] ?? 1, 'Quantity', 1);
            $taken[$id] = ($taken[$id] ?? 0) + $qty;
            if ($taken[$id] > $product['stock']) {
                throw new ApiError("Only {$product['stock']} of {$product['name']} left in stock", 409);
            }

            $raw = $line['unit_price'] ?? null;
            $price = ($raw === null || $raw === '') ? (int) $product['sell_price'] : money($raw, 'Price');
            $reason = null;
            if ($price !== (int) $product['sell_price']) {
                $reason = text($line['price_reason'] ?? null, "A reason for changing the price of {$product['name']}", true, 255, 3);
                if ($user['role'] !== 'owner' && $price < $product['min_price']) {
                    $floor = number_format($product['min_price'] / 100);
                    throw new ApiError("{$product['name']} cannot be sold below KES $floor. Ask the owner to approve a lower price.", 403);
                }
            }

            $serial = text($line['serial_number'] ?? null, 'Serial number', false, 60);
            if ($product['tracks_serial']) {
                if ($qty !== 1 || $serial === null) {
                    throw new ApiError("{$product['name']} needs a serial number, one line per unit");
                }
                $serial = strtoupper($serial);
                $soldBefore = row(
                    "SELECT 1 FROM sale_items i JOIN sales s ON s.id = i.sale_id
                     WHERE i.product_id = ? AND i.serial_number = ? AND s.status = 'completed'",
                    [$id, $serial]
                );
                if (isset($serialsInCart["$id:$serial"]) || $soldBefore) {
                    throw new ApiError("Serial number $serial has already been sold", 409);
                }
                $serialsInCart["$id:$serial"] = true;
            } else {
                $serial = null;
            }

            $items[] = [
                'product_id' => $id,
                'product_name' => $product['name'],
                'quantity' => $qty,
                'list_price' => (int) $product['sell_price'],
                'unit_price' => $price,
                'buy_price' => (int) $product['buy_price'],
                'price_reason' => $reason,
                'serial_number' => $serial,
            ];
            $total += $price * $qty;
        }

        $saleId = insert('sales', [
            'seller_id' => $user['id'],
            'payment_method' => $method,
            'mpesa_ref' => $mpesaRef,
            'customer_name' => text($data['customer_name'] ?? null, 'Customer name', false, 120),
            'customer_phone' => text($data['customer_phone'] ?? null, 'Customer phone', false, 30),
            'total' => $total,
            'created_at' => stamp($at),
        ]);
        $receipt = sprintf('R%05d', $saleId);
        update_row('sales', $saleId, ['receipt_no' => $receipt]);

        $changed = [];
        foreach ($items as $item) {
            insert('sale_items', ['sale_id' => $saleId] + $item);
            if ($item['unit_price'] !== $item['list_price']) {
                $changed[] = [
                    'product' => $item['product_name'],
                    'list' => shillings($item['list_price']),
                    'sold' => shillings($item['unit_price']),
                    'reason' => $item['price_reason'],
                ];
            }
        }
        foreach ($taken as $productId => $qty) {
            move_stock($user, $productId, -$qty, 'sale', $receipt, null, $at);
        }
        audit($user, 'sale.create', 'sale', $saleId, ['receipt' => $receipt, 'total' => shillings($total), 'method' => $method, 'price_changes' => $changed], $at);

        return row('SELECT * FROM sales WHERE id = ?', [$saleId]);
    });
}

function void_sale(array $user, int $saleId, $reason): array
{
    return transaction(function () use ($user, $saleId, $reason) {
        $sale = row('SELECT * FROM sales WHERE id = ?', [$saleId]);
        if (!$sale) {
            throw new ApiError('Sale not found', 404);
        }
        if ($sale['status'] !== 'completed') {
            throw new ApiError('This sale was already voided', 409);
        }
        $reason = text($reason, 'A reason for voiding', true, 255, 3);

        update_row('sales', $saleId, ['status' => 'voided', 'void_reason' => $reason, 'voided_by_id' => $user['id'], 'voided_at' => stamp()]);
        foreach (query('SELECT * FROM sale_items WHERE sale_id = ?', [$saleId])->fetchAll() as $item) {
            move_stock($user, (int) $item['product_id'], (int) $item['quantity'], 'void', $sale['receipt_no'], $reason);
        }
        audit($user, 'sale.void', 'sale', $saleId, ['receipt' => $sale['receipt_no'], 'total' => shillings($sale['total']), 'reason' => $reason]);
        return row('SELECT * FROM sales WHERE id = ?', [$saleId]);
    });
}
