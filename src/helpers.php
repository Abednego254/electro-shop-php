<?php

class ApiError extends Exception
{
    public function __construct(string $message, int $status = 400)
    {
        parent::__construct($message, $status);
    }
}

function input(): array
{
    $data = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($data) ? $data : [];
}

/** A query-string value as a string; '' when missing. */
function arg(string $name): string
{
    return is_string($_GET[$name] ?? null) ? $_GET[$name] : '';
}

// ---- time -----------------------------------------------------------------

function utcnow(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

function stamp(?DateTimeImmutable $at = null): string
{
    return ($at ?? utcnow())->format('Y-m-d\TH:i:s.u');
}

function iso(?string $stored): ?string
{
    return $stored ? $stored . 'Z' : null;
}

/** Shop-local dates (YYYY-MM-DD, inclusive) to a UTC [start, end) window. Defaults to today. */
function local_range(string $from, string $to): array
{
    $env = getenv('TZ_OFFSET_HOURS');
    $offset = $env === false ? 3 : (int) $env;
    $today = utcnow()->modify("$offset hours")->format('Y-m-d');
    $parse = function (string $value) use ($today): DateTimeImmutable {
        $value = $value ?: $today;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new ApiError('Dates must look like 2026-12-23');
        }
        return $date;
    };
    $first = $parse($from);
    $last = $parse($to);
    if ($last < $first) {
        throw new ApiError('The end date is before the start date');
    }
    $back = (-$offset) . ' hours';
    return [stamp($first->modify($back)), stamp($last->modify('+1 day')->modify($back))];
}

// ---- input checks ----------------------------------------------------------

/** Returns whole cents. */
function money($value, string $field = 'Price'): int
{
    if (!is_numeric($value) || !is_finite((float) $value) || abs((float) $value) >= 1e10) {
        throw new ApiError("$field must be a number");
    }
    if ((float) $value < 0) {
        throw new ApiError("$field cannot be negative");
    }
    return (int) round((float) $value * 100);
}

function shillings(int $cents): float
{
    return $cents / 100;
}

function whole($value, string $field, int $minimum = 0): int
{
    $number = filter_var(is_float($value) ? (int) $value : $value, FILTER_VALIDATE_INT);
    if ($number === false || is_bool($value)) {
        throw new ApiError("$field must be a whole number");
    }
    if ($number < $minimum) {
        throw new ApiError("$field must be at least $minimum");
    }
    return $number;
}

function text($value, string $field, bool $required = true, int $maxLen = 255, int $minLen = 1): ?string
{
    $value = is_scalar($value) ? trim((string) $value) : '';
    $length = preg_match_all('/./us', $value);
    if ($required && $length < $minLen) {
        throw new ApiError($minLen === 1 ? "$field is required" : "$field needs at least $minLen characters");
    }
    preg_match('/^.{0,' . $maxLen . '}/us', $value, $m);
    return ($m[0] ?? '') === '' ? null : $m[0];
}

// ---- login tokens (HS256 JWT) ----------------------------------------------

function secret_key(): string
{
    $env = getenv('JWT_SECRET_KEY');
    if ($env) {
        return $env;
    }
    $file = data_dir() . '/secret.key';
    if (!is_file($file)) {
        file_put_contents($file, bin2hex(random_bytes(32)), LOCK_EX);
    }
    return trim(file_get_contents($file));
}

function b64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function make_token(int $userId): string
{
    $head = b64url('{"alg":"HS256","typ":"JWT"}');
    $body = b64url(json_encode(['sub' => $userId, 'exp' => time() + 12 * 3600]));
    return "$head.$body." . b64url(hash_hmac('sha256', "$head.$body", secret_key(), true));
}

/** Checks the account in the database on every request, so disabling or demoting someone takes effect at once. */
function require_user(string $who): array
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $parts = explode('.', preg_replace('/^Bearer\s+/i', '', $header));
    if (count($parts) !== 3 || !hash_equals(b64url(hash_hmac('sha256', "$parts[0].$parts[1]", secret_key(), true)), $parts[2])) {
        throw new ApiError('Please log in', 401);
    }
    $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (($claims['exp'] ?? 0) < time()) {
        throw new ApiError('Your session expired. Please log in again.', 401);
    }
    $user = row('SELECT * FROM users WHERE id = ?', [$claims['sub'] ?? 0]);
    if (!$user || !$user['is_active']) {
        throw new ApiError('This account is disabled', 401);
    }
    if ($who === 'owner' && $user['role'] !== 'owner') {
        throw new ApiError('Only the owner can do this', 403);
    }
    return $user;
}

// ---- the two append-only records -------------------------------------------

function audit(?array $user, string $action, ?string $entity = null, ?int $entityId = null, ?array $detail = null, ?DateTimeImmutable $at = null): void
{
    insert('audit_log', [
        'user_id' => $user['id'] ?? null,
        'action' => $action,
        'entity' => $entity,
        'entity_id' => $entityId,
        'detail' => $detail === null ? null : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        'created_at' => stamp($at),
    ]);
}

function move_stock(array $user, int $productId, int $change, string $reason, ?string $reference = null, ?string $note = null, ?DateTimeImmutable $at = null): void
{
    query('UPDATE products SET stock = stock + ? WHERE id = ?', [$change, $productId]);
    insert('stock_movements', [
        'product_id' => $productId,
        'change' => $change,
        'balance_after' => (int) row('SELECT stock FROM products WHERE id = ?', [$productId])['stock'],
        'reason' => $reason,
        'reference' => $reference,
        'note' => $note,
        'user_id' => $user['id'],
        'created_at' => stamp($at),
    ]);
}
