<?php

return [

    /*
    |--------------------------------------------------------------------------
    | SSO consumer (this Laravel app)
    |--------------------------------------------------------------------------
    |
    | DMS issues a short-lived JWT and redirects the browser here. This app
    | does not decode that JWT. It POSTs the token to
    | DMS POST /api/sso/{client_id}/validate and logs the user in with the
    | email (and profile fields) returned.
    |
    | SSO_CLIENT_ID must match this app’s registration on DMS (JWT audience).
    | SSO_DMS_BASE_URL is required for Login via DMS and token validation
    | (DMS origin, no /api suffix).
    |
    | On validation failure, the browser is sent to the local login page.
    | Successful login always goes to post_login_path on this site.
    |
    */

    'client_id' => env('SSO_CLIENT_ID', 'packrs-accounting'),

    'dms_base_url' => env('SSO_DMS_BASE_URL'),

    'post_login_path' => env('SSO_POST_LOGIN_PATH', '/dashboard'),

    /*
     | Login page “Login via DMS” — label only in the SPA.
     | The link goes to local GET /sso/login-with-dms, which mints a redirect URL from DMS.
     */
    'dms_login_label' => env('SSO_DMS_LOGIN_LABEL', 'Login via DMS'),

    /*
     | Shared with DMS for this client: Bearer token for
     | POST /api/sso/{client_id}/login-intent.
     | Not the SSO private key — that stays on DMS.
     */
    'shared_redirect_token' => env('SSO_SHARED_REDIRECT_TOKEN'),

    /*
     | Global users.role assigned to a newly provisioned SSO user.
     | Existing users keep whatever role they already have.
     | Valid values: super_admin, company_admin, accountant, viewer.
     */
    'default_role' => env('SSO_DEFAULT_ROLE', 'viewer'),

    /*
     | company_users.role granted to SSO vendor logins on their auto-provisioned
     | company. Must be a key from CompanyFeature::ROLE_ACTIONS (or a custom
     | company role key). Default: company_admin.
     */
    'vendor_company_role' => env('SSO_VENDOR_COMPANY_ROLE', 'company_admin'),

];
