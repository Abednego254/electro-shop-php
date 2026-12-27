<?php

function auth_login(): array
{
    $data = input();
    $username = strtolower((string) text($data['username'] ?? null, 'Username', false));
    $user = row('SELECT * FROM users WHERE username = ?', [$username]);
    $password = is_string($data['password'] ?? null) ? $data['password'] : '';

    if (!$user || !password_verify($password, $user['password_hash'])) {
        audit($user, 'login.failed', 'user', $user['id'] ?? null, ['username' => $username]);
        return [['error' => 'Wrong username or password'], 401];
    }
    if (!$user['is_active']) {
        return [['error' => 'This account is disabled. Ask the owner.'], 403];
    }
    audit($user, 'login', 'user', $user['id']);
    return [['access_token' => make_token($user['id']), 'user' => user_json($user)]];
}

function auth_me(array $user): array
{
    return [user_json($user)];
}
