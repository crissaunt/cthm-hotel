<?php

namespace App\Models;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * Every request starts by checking its token. This reads the token, its user, the user's permissions and the hotels
 * they work in with one query instead of four. Nothing is kept for the next request, so a cancelled token, a
 * deactivated user or a changed role counts at once.
 */
class PersonalAccessToken extends SanctumToken
{
    /** Marks the token's own columns in the shared row. */
    private const PREFIX = 'token__';

    private const COLUMNS = ['id', 'tokenable_type', 'tokenable_id', 'name', 'token', 'abilities', 'last_used_at', 'expires_at', 'created_at', 'updated_at'];

    /**
     * @param  string  $token
     * @return static|null
     */
    public static function findToken($token)
    {
        [$id, $secret] = str_contains($token, '|') ? explode('|', $token, 2) : [null, $token];

        if ($id === null || ! ctype_digit($id)) {
            return parent::findToken($token);
        }

        $user = new User;
        $row = DB::table('personal_access_tokens')
            ->join('users', 'users.id', '=', 'personal_access_tokens.tokenable_id')
            ->where('personal_access_tokens.id', $id)
            ->where('personal_access_tokens.tokenable_type', $user->getMorphClass())
            ->select('users.*')
            ->addSelect(array_map(fn (string $column): string => "personal_access_tokens.{$column} as ".self::PREFIX.$column, self::COLUMNS))
            ->selectSub(self::joined('permissions.key', DB::table('role_user')
                ->join('permission_role', 'permission_role.role_id', '=', 'role_user.role_id')
                ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                ->whereColumn('role_user.user_id', 'users.id')), self::PREFIX.'permission_keys')
            ->selectSub(self::joined('property_user.property_id', DB::table('property_user')
                ->whereColumn('property_user.user_id', 'users.id')), self::PREFIX.'property_ids')
            ->first();

        if ($row === null || ! hash_equals($row->{self::PREFIX.'token'}, hash('sha256', $secret))) {
            return null;
        }

        $token = [];
        $attributes = [];

        foreach ((array) $row as $column => $value) {
            if (str_starts_with($column, self::PREFIX)) {
                $token[substr($column, strlen(self::PREFIX))] = $value;
            } else {
                $attributes[$column] = $value;
            }
        }

        $user = $user->newFromBuilder($attributes);
        $user->rememberAccess(
            self::split($token['permission_keys']),
            array_map(intval(...), self::split($token['property_ids'])),
        );

        unset($token['permission_keys'], $token['property_ids']);

        return (new static)->newFromBuilder($token)->setRelation('tokenable', $user);
    }

    /** The values of one column over all rows of the query, joined with commas. */
    private static function joined(string $column, Builder $query): Builder
    {
        return $query->selectRaw($query->getConnection()->getDriverName() === 'pgsql'
            ? "string_agg(distinct cast({$column} as text), ',')"
            : "group_concat(distinct {$column})");
    }

    /**
     * @return list<string>
     */
    private static function split(?string $values): array
    {
        return $values === null || $values === '' ? [] : explode(',', $values);
    }
}
