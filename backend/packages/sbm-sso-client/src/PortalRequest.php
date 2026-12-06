<?php

namespace Sbm\SsoClient;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** Verifies a portal-to-subsystem call signed with the shared sync secret. */
final class PortalRequest
{
    /** Calls older than this (or this far in the future) are rejected, in milliseconds. */
    public const MAX_AGE_MS = 300_000;

    /** @return array<string, mixed>|JsonResponse the signed payload, or the rejection to send back */
    public static function verify(Request $request, CentralSession $central): array|JsonResponse
    {
        $secret = (string) config('sbm-sso.sync_secret');
        abort_unless($central->configured() && strlen($secret) >= 32, 404);
        $body = $request->getContent();
        if (! hash_equals(hash_hmac('sha256', $body, $secret), (string) $request->header('X-Sbm-Signature'))) {
            return response()->json(['status' => 'invalid_signature'], 401);
        }
        $data = json_decode($body, true);
        $issuedAt = is_array($data) ? ($data['issued_at'] ?? null) : null;
        if (! is_int($issuedAt) || abs(self::nowMs() - $issuedAt) > self::MAX_AGE_MS) {
            return response()->json(['status' => 'invalid'], 422);
        }

        return $data;
    }

    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    public static function validSubject(mixed $subject): bool
    {
        return is_string($subject) && $subject !== '' && strlen($subject) <= 255;
    }

    /** A bcrypt hash this application's own hasher would accept. */
    public static function validHash(mixed $hash): bool
    {
        return is_string($hash) && Hash::isHashed($hash) && Hash::verifyConfiguration($hash);
    }
}
