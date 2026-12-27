<?php
// Money is stored as whole cents so that sums never drift.

function data_dir(): string
{
    return getenv('SHOP_DATA') ?: dirname(__DIR__) . '/data';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . data_dir() . '/shop.db', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA foreign_keys = ON');
        create_tables($pdo);
    }
    return $pdo;
}

function create_tables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE, full_name TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT 'employee', password_hash TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
        CREATE TABLE IF NOT EXISTS products (
            id INTEGER PRIMARY KEY AUTOINCREMENT, sku TEXT NOT NULL UNIQUE, name TEXT NOT NULL, category TEXT NOT NULL,
            buy_price INTEGER NOT NULL, sell_price INTEGER NOT NULL, min_price INTEGER NOT NULL,
            stock INTEGER NOT NULL DEFAULT 0, reorder_level INTEGER NOT NULL DEFAULT 3,
            tracks_serial INTEGER NOT NULL DEFAULT 0, warranty_months INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1);
        CREATE TABLE IF NOT EXISTS sales (
            id INTEGER PRIMARY KEY AUTOINCREMENT, receipt_no TEXT UNIQUE, seller_id INTEGER NOT NULL REFERENCES users(id),
            payment_method TEXT NOT NULL, mpesa_ref TEXT UNIQUE, customer_name TEXT, customer_phone TEXT,
            total INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'completed', void_reason TEXT,
            voided_by_id INTEGER REFERENCES users(id), voided_at TEXT, created_at TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS sale_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT, sale_id INTEGER NOT NULL REFERENCES sales(id),
            product_id INTEGER NOT NULL REFERENCES products(id), product_name TEXT NOT NULL, quantity INTEGER NOT NULL,
            list_price INTEGER NOT NULL, unit_price INTEGER NOT NULL, buy_price INTEGER NOT NULL,
            price_reason TEXT, serial_number TEXT);
        CREATE TABLE IF NOT EXISTS stock_movements (
            id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL REFERENCES products(id),
            change INTEGER NOT NULL, balance_after INTEGER NOT NULL, reason TEXT NOT NULL, reference TEXT, note TEXT,
            user_id INTEGER NOT NULL REFERENCES users(id), created_at TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER REFERENCES users(id), action TEXT NOT NULL,
            entity TEXT, entity_id INTEGER, detail TEXT, created_at TEXT NOT NULL);
        CREATE INDEX IF NOT EXISTS ix_sales_created ON sales(created_at);
        CREATE INDEX IF NOT EXISTS ix_items_sale ON sale_items(sale_id);
    ");
}

function query(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function row(string $sql, array $params = []): ?array
{
    return query($sql, $params)->fetch() ?: null;
}

function insert(string $table, array $values): int
{
    $cols = implode(', ', array_keys($values));
    $marks = implode(', ', array_fill(0, count($values), '?'));
    query("INSERT INTO $table ($cols) VALUES ($marks)", array_values($values));
    return (int) db()->lastInsertId();
}

function update_row(string $table, int $id, array $values): void
{
    $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($values)));
    query("UPDATE $table SET $set WHERE id = ?", [...array_values($values), $id]);
}

/** Runs $work holding the write lock from the start, so two tills cannot both sell the last item. */
function transaction(callable $work)
{
    db()->exec('BEGIN IMMEDIATE');
    $GLOBALS['in_transaction'] = true;
    try {
        $result = $work();
        db()->exec('COMMIT');
        $GLOBALS['in_transaction'] = false;
        return $result;
    } catch (Throwable $e) {
        rollback();
        throw $e;
    }
}

function rollback(): void
{
    if (!empty($GLOBALS['in_transaction'])) {
        db()->exec('ROLLBACK');
        $GLOBALS['in_transaction'] = false;
    }
}
