<?php

namespace Sbm\SsoClient;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Applies a portal password change, signed with the shared sync secret, to the linked local account. */
class PasswordSyncController
{
    public function __invoke(Request $request, CentralSession $central)
    {
        $data = PortalRequest::verify($request, $central);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $subject = $data['sub'] ?? null;
        $hash = $data['password_hash'] ?? null;
        $issuedAt = $data['issued_at'];
        if (! PortalRequest::validSubject($subject) || ! PortalRequest::validHash($hash)) {
            return response()->json(['status' => 'invalid'], 422);
        }
        // A person who has not opened this app through the portal yet is linked under the usual auto-link rules.
        $link = AccountLink::where('issuer', config('sbm-sso.issuer'))->where('subject', $subject)
            ->where('application_id', config('sbm-sso.application_id'))->first()
            ?? $central->autoLink($subject, ['email' => $data['email'] ?? null, 'email_verified' => $data['email_verified'] ?? null]);
        $user = $link ? $central->localUser($link) : null;
        if (! $user) {
            return response()->json(['status' => 'not_linked'], 202);
        }
        $applied = DB::transaction(function () use ($link, $user, $hash, $issuedAt): bool {
            $link = AccountLink::whereKey($link->id)->lockForUpdate()->first();
            if ($link->password_synced_at !== null && $link->password_synced_at >= $issuedAt) {
                return false;
            }
            if (! hash_equals((string) $user->getAuthPassword(), $hash)) {
                $user->forceFill(['password' => $hash]);
                // A new password also ends "remember me" sign-ins made with the old one.
                $user->setRememberToken(Str::random(60));
                $user->save();
            }
            $link->forceFill(['password_synced_at' => $issuedAt])->save();

            return true;
        });
        if ($applied) {
            logger()->info('SmartBusinessManager password change applied.', ['user_id' => $user->getAuthIdentifier()]);
        }

        return response()->json(['status' => $applied ? 'updated' : 'stale'], $applied ? 200 : 409);
    }
}
