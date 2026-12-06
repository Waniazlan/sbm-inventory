<?php

use App\Models\User;

return [
    'enabled' => (bool) env('SBM_SSO_ENABLED', false),
    // Canonical public portal URL. HTTPS is required except on loopback development hosts.
    'issuer' => rtrim((string) env('SBM_SSO_ISSUER', ''), '/'),
    'client_id' => env('SBM_SSO_CLIENT_ID', ''),
    'client_secret' => env('SBM_SSO_CLIENT_SECRET', ''),
    'redirect_uri' => env('SBM_SSO_REDIRECT_URI', ''),
    'application_id' => (int) env('SBM_SSO_APPLICATION_ID', 0),
    'branch_id' => (int) env('SBM_SSO_BRANCH_ID', 0),
    // Only Tracking has shop-scoped users. Set this explicitly there.
    'local_shop_id' => env('SBM_SSO_LOCAL_SHOP_ID'),
    // Let any active local account (not only role=admin) sign in through SSO once linked.
    'allow_staff' => (bool) env('SBM_SSO_ALLOW_STAFF', false),
    // On first SSO sign-in, link by email only when the portal marks the email verified and exactly one
    // active local account has it. Requires allow_staff. Existing links are never replaced.
    'auto_link' => (bool) env('SBM_SSO_AUTO_LINK', false),
    // Shared secret from the portal's `sso:sync-secret`; lets the portal push password changes to linked accounts.
    'sync_secret' => (string) env('SBM_SSO_SYNC_SECRET', ''),
    // Refuse this app's own password form for portal-linked accounts. Local administrators keep it for emergencies.
    'block_password_login' => (bool) env('SBM_SSO_BLOCK_PASSWORD_LOGIN', false),
    // Local roles the portal may assign when it creates or updates staff here, for example "admin,cashier".
    'local_roles' => array_values(array_filter(array_map('trim', explode(',', (string) env('SBM_SSO_LOCAL_ROLES', ''))))),
    'user_model' => User::class,
    'home_path' => '/',
    'login_path' => '/login',
];
