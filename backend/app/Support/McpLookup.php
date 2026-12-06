<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use InvalidArgumentException;

/**
 * Resolve the people, departments and companies an MCP tool argument names,
 * by id, email or exact name (case ignored).
 */
class McpLookup
{
    public static function department(string $value): Department
    {
        $value = trim($value);

        $department = ctype_digit($value)
            ? Department::query()->find((int) $value)
            : Department::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($value)])->first();

        if (! $department) {
            $names = Department::query()->orderBy('name')->pluck('name')->implode(', ');

            throw new InvalidArgumentException("Department \"{$value}\" was not found. Departments: {$names}.");
        }

        return $department;
    }

    public static function user(string $value): User
    {
        $value = trim($value);

        $query = User::query()->where('is_approved', true);

        if (ctype_digit($value)) {
            $user = (clone $query)->find((int) $value);
        } else {
            $lower = mb_strtolower($value);
            $user = (clone $query)->whereRaw('LOWER(email) = ?', [$lower])->first();

            if (! $user) {
                $matches = (clone $query)
                    ->where(fn ($q) => $q->whereRaw('LOWER(full_name) = ?', [$lower])->orWhereRaw('LOWER(name) = ?', [$lower]))
                    ->limit(5)
                    ->get();

                if ($matches->count() > 1) {
                    $options = $matches->map(fn (User $u) => "{$u->id} ({$u->email})")->implode(', ');

                    throw new InvalidArgumentException("More than one employee is called \"{$value}\": {$options}. Pass the id or email.");
                }

                $user = $matches->first();
            }
        }

        if (! $user) {
            throw new InvalidArgumentException("User \"{$value}\" was not found. Use a user id, email or full name.");
        }

        return $user;
    }

    public static function company(string $value): Company
    {
        $value = trim($value);

        $company = ctype_digit($value)
            ? Company::query()->find((int) $value)
            : Company::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($value)])->first();

        if (! $company) {
            $names = Company::query()->orderBy('name')->pluck('name')->implode(', ');

            throw new InvalidArgumentException("Company \"{$value}\" was not found. Companies: {$names}.");
        }

        return $company;
    }
}
