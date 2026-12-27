<?php

const ROLES = ['owner', 'employee'];

function new_password($value): string
{
    $value = is_scalar($value) ? (string) $value : '';
    if (strlen($value) < 6) {
        throw new ApiError('The password needs at least 6 characters');
    }
    return password_hash($value, PASSWORD_DEFAULT);
}

function staff_list(): array
{
    return [array_map('user_json', query('SELECT * FROM users ORDER BY role DESC, full_name')->fetchAll())];
}

function staff_create(array $user): array
{
    $data = input();
    return transaction(function () use ($user, $data) {
        $username = strtolower(text($data['username'] ?? null, 'Username', true, 80, 3));
        if (row('SELECT 1 FROM users WHERE username = ?', [$username])) {
            throw new ApiError('That username is taken', 409);
        }
        $role = $data['role'] ?? 'employee';
        if (!in_array($role, ROLES, true)) {
            throw new ApiError('Role must be owner or employee');
        }
        $id = insert('users', [
            'username' => $username,
            'full_name' => text($data['full_name'] ?? null, 'Full name', true, 120),
            'role' => $role,
            'password_hash' => new_password($data['password'] ?? null),
        ]);
        audit($user, 'staff.create', 'user', $id, ['username' => $username, 'role' => $role]);
        return [user_json(row('SELECT * FROM users WHERE id = ?', [$id])), 201];
    });
}

function staff_update(array $user, int $id): array
{
    $data = input();
    return transaction(function () use ($user, $id, $data) {
        $person = row('SELECT * FROM users WHERE id = ?', [$id]);
        if (!$person) {
            throw new ApiError('Person not found', 404);
        }
        $new = [];
        $changes = [];
        if (array_key_exists('full_name', $data)) {
            $new['full_name'] = $changes['full_name'] = text($data['full_name'], 'Full name', true, 120);
        }
        if (array_key_exists('role', $data) && $data['role'] !== $person['role']) {
            if (!in_array($data['role'], ROLES, true)) {
                throw new ApiError('Role must be owner or employee');
            }
            $new['role'] = $changes['role'] = $data['role'];
        }
        if (array_key_exists('is_active', $data) && !empty($data['is_active']) !== (bool) $person['is_active']) {
            $changes['is_active'] = !empty($data['is_active']);
            $new['is_active'] = (int) $changes['is_active'];
        }
        if (!empty($data['password'])) {
            $new['password_hash'] = new_password($data['password']);
            $changes['password'] = 'reset';
        }
        if ($new) {
            update_row('users', $id, $new);
        }
        if (!row("SELECT 1 FROM users WHERE role = 'owner' AND is_active = 1")) {
            throw new ApiError('There must be at least one active owner');
        }
        if ($changes) {
            audit($user, 'staff.update', 'user', $id, ['username' => $person['username']] + $changes);
        }
        return [user_json(row('SELECT * FROM users WHERE id = ?', [$id]))];
    });
}
