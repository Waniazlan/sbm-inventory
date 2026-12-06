<?php

namespace Sbm\SsoClient;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lets the portal manage this application's staff accounts: report the local roles, create or update
 * (and reactivate) a person's account, or deactivate it. Accounts are never deleted, so history stays intact.
 */
class ProvisionController
{
    public function __invoke(Request $request, CentralSession $central)
    {
        $data = PortalRequest::verify($request, $central);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        return match ($data['action'] ?? null) {
            'describe' => response()->json(['status' => 'ok', 'roles' => $this->roles()]),
            'upsert' => $this->upsert($data),
            'deactivate' => $this->deactivate($data),
            default => response()->json(['status' => 'invalid'], 422),
        };
    }

    private function upsert(array $data): JsonResponse
    {
        $subject = $data['sub'] ?? null;
        $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
        $email = is_string($data['email'] ?? null) ? mb_strtolower(trim($data['email'])) : '';
        $role = $data['role'] ?? null;
        $hash = $data['password_hash'] ?? null;
        if (! PortalRequest::validSubject($subject) || $name === '' || mb_strlen($name) > 150
            || ! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 200
            || ($role !== null && ! in_array($role, $this->roles(), true)) || ! PortalRequest::validHash($hash)) {
            return $this->reply('invalid', 422);
        }
        // Only an administrator-verified portal email may claim or create a local account.
        if (($data['email_verified'] ?? null) !== true) {
            return $this->reply('unverified', 422);
        }
        $shop = $this->scopedToShop() ? (int) config('sbm-sso.local_shop_id') : null;
        if ($this->scopedToShop() && ! $shop) {
            return $this->reply('misconfigured', 422);
        }
        $issuedAt = $data['issued_at'];

        return DB::transaction(function () use ($subject, $name, $email, $role, $hash, $shop, $issuedAt): JsonResponse {
            $link = AccountLink::where($this->identity())->where('subject', $subject)->lockForUpdate()->first();
            if ($link?->provisioned_at !== null && $link->provisioned_at >= $issuedAt) {
                return $this->reply('stale', 409);
            }
            $user = $link ? $this->users()->find($link->user_id) : null;
            if (! $user) {
                $matches = $this->users()->whereRaw('lower(email) = ?', [$email])->limit(2)->lockForUpdate()->get();
                if ($matches->count() > 1 || ($matches->count() === 1
                    && AccountLink::where($this->identity())->where('user_id', $matches->first()->getKey())->exists())) {
                    return $this->reply('conflict', 409);
                }
                $user = $matches->first();
            }
            if ($user && $shop !== null && (int) $user->shop_id !== $shop) {
                return $this->reply('conflict', 409);
            }
            $created = ! $user;
            if ($created) {
                if ($role === null) {
                    return $this->reply('role_required', 422);
                }
                $model = config('sbm-sso.user_model');
                $user = (new $model)->forceFill(['email' => $email, ...($shop !== null ? ['shop_id' => $shop] : [])]);
            } elseif ($role !== null && $role !== 'admin' && $user->role === 'admin' && $this->lastActiveAdmin($user)) {
                return $this->reply('last_admin', 409);
            }
            if (method_exists($user, 'trashed') && $user->trashed()) {
                $user->{$user->getDeletedAtColumn()} = null;
            }
            $user->forceFill(['name' => $name, 'active' => true, ...($role !== null ? ['role' => $role] : [])]);
            $passwordIsNewer = ! $link || $link->password_synced_at === null || $link->password_synced_at < $issuedAt;
            if ($passwordIsNewer && ! hash_equals((string) $user->getAuthPassword(), $hash)) {
                $user->forceFill(['password' => $hash]);
                if (! $created) {
                    $user->setRememberToken(Str::random(60));
                }
            }
            $user->save();
            $link ??= new AccountLink([...$this->identity(), 'subject' => $subject]);
            $link->forceFill([
                'branch_id' => config('sbm-sso.branch_id'), 'user_id' => (int) $user->getKey(), 'local_shop_id' => $shop,
                'provisioned_at' => $issuedAt, 'password_synced_at' => $passwordIsNewer ? $issuedAt : $link->password_synced_at,
            ])->save();
            logger()->info('SmartBusinessManager staff account '.($created ? 'created.' : 'updated.'), ['user_id' => $user->getKey()]);

            return $this->reply($created ? 'created' : 'updated', $created ? 201 : 200, ['role' => $user->role]);
        });
    }

    private function deactivate(array $data): JsonResponse
    {
        $subject = $data['sub'] ?? null;
        if (! PortalRequest::validSubject($subject)) {
            return $this->reply('invalid', 422);
        }
        $issuedAt = $data['issued_at'];

        return DB::transaction(function () use ($subject, $issuedAt): JsonResponse {
            $link = AccountLink::where($this->identity())->where('subject', $subject)->lockForUpdate()->first();
            $user = $link ? $this->users()->find($link->user_id) : null;
            if (! $user) {
                return $this->reply('not_linked', 202);
            }
            if ($link->provisioned_at !== null && $link->provisioned_at >= $issuedAt) {
                return $this->reply('stale', 409);
            }
            // Never lock everyone out: the last active local administrator stays usable.
            if ($user->active && $user->role === 'admin' && $this->lastActiveAdmin($user)) {
                return $this->reply('last_admin', 409);
            }
            $user->forceFill(['active' => false]);
            $user->setRememberToken(Str::random(60));
            $user->save();
            $link->forceFill(['provisioned_at' => $issuedAt])->save();
            logger()->info('SmartBusinessManager staff account deactivated.', ['user_id' => $user->getKey()]);

            return $this->reply('deactivated');
        });
    }

    /** @return array<int, string> */
    private function roles(): array
    {
        return array_values((array) config('sbm-sso.local_roles'));
    }

    private function identity(): array
    {
        return ['issuer' => config('sbm-sso.issuer'), 'application_id' => config('sbm-sso.application_id')];
    }

    /** Soft-deleted accounts are included so a returning person gets their old account back. */
    private function users()
    {
        $model = config('sbm-sso.user_model');

        return in_array(SoftDeletes::class, class_uses_recursive($model), true) ? $model::withTrashed() : $model::query();
    }

    private function scopedToShop(): bool
    {
        $model = config('sbm-sso.user_model');

        return Schema::hasColumn((new $model)->getTable(), 'shop_id');
    }

    private function lastActiveAdmin(mixed $user): bool
    {
        $model = config('sbm-sso.user_model');

        return $model::where('role', 'admin')->where('active', true)->whereKeyNot($user->getKey())->doesntExist();
    }

    private function reply(string $status, int $code = 200, array $extra = []): JsonResponse
    {
        return response()->json(['status' => $status, ...$extra], $code);
    }
}
