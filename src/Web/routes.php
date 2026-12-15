<?php

/**
 * Web routes. Each handler receives (Request, App) and returns a Response.
 * Every POST is CSRF-checked by App before the handler runs.
 *
 * Reserved URL prefixes (see docs/design.md):
 *   /s/{token}   share links (guests, token recipients, public)
 *   /r/{token}   upload requests
 *   /app/...     pages for signed-in users
 *   /admin/...   administration
 *   /api/...     internal JSON API (uploads; more in later phases)
 */

declare(strict_types=1);

use Kneppetelt\Core\App;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\Router;
use Kneppetelt\Web\Controllers\AccountController;
use Kneppetelt\Web\Controllers\Admin\AdminController;
use Kneppetelt\Web\Controllers\Admin\GroupsController;
use Kneppetelt\Web\Controllers\Admin\SpacesController;
use Kneppetelt\Web\Controllers\Admin\SsoController;
use Kneppetelt\Web\Controllers\Admin\StoragesController;
use Kneppetelt\Web\Controllers\Admin\UsersController;
use Kneppetelt\Web\Controllers\AuthController;
use Kneppetelt\Web\Controllers\FilesController;
use Kneppetelt\Web\Controllers\HelpController;
use Kneppetelt\Web\Controllers\PeopleController;
use Kneppetelt\Web\Controllers\PublicLinkController;
use Kneppetelt\Web\Controllers\PublicRequestController;
use Kneppetelt\Web\Controllers\RequestsController;
use Kneppetelt\Web\Controllers\SharingController;
use Kneppetelt\Web\Controllers\UploadApiController;

return static function (Router $router, App $app): void {
    $auth = new AuthController();
    $help = new HelpController();
    $account = new AccountController();
    $admin = new AdminController();
    $users = new UsersController();
    $files = new FilesController();
    $uploads = new UploadApiController();
    $storages = new StoragesController();
    $spaces = new SpacesController();
    $groups = new GroupsController();
    $sso = new SsoController();
    $sharing = new SharingController();
    $public = new PublicLinkController();
    $people = new PeopleController();
    $requests = new RequestsController();
    $publicRequests = new PublicRequestController();

    // Sign-in
    $router->get('/', [$auth, 'home']);
    // Browsers ask for /favicon.ico by themselves; the page head names the SVG icon.
    $router->get('/favicon.ico', static fn (Request $request, App $app): Response => Response::redirect(
        $app->url->asset('assets/img/favicon.svg'),
        301,
    )->setHeader('Cache-Control', 'public, max-age=86400'));
    $router->get('/help', [$help, 'index']);
    $router->get('/help/img/{file}', [$help, 'image']);
    $router->get('/help/{page}', [$help, 'page']);
    $router->get('/login', [$auth, 'loginForm']);
    $router->post('/login', [$auth, 'login']);
    $router->get('/login/mfa', [$auth, 'mfaForm']);
    $router->get('/login/sso/callback', [$auth, 'ssoCallback']);
    $router->get('/login/sso/{uuid}', [$auth, 'ssoStart']);
    $router->post('/login/mfa', [$auth, 'mfa']);
    $router->post('/login/mfa/email', [$auth, 'mfaSendEmail']);
    $router->post('/logout', [$auth, 'logout']);
    $router->get('/password/forgot', [$auth, 'forgotForm']);
    $router->post('/password/forgot', [$auth, 'forgot']);
    $router->get('/password/set/{token}', [$auth, 'setPasswordForm']);
    $router->post('/password/set/{token}', [$auth, 'setPassword']);

    // Signed-in users
    $router->get('/app', [$files, 'home']);

    // Files (corp users). A path naming a file downloads it.
    $router->get('/app/spaces/{slug}', [$files, 'browse']);
    $router->get('/app/spaces/{slug}/{path:.+}', [$files, 'browse']);
    $router->post('/app/spaces/{slug}/folders', [$files, 'createFolder']);
    $router->post('/app/spaces/{slug}/pick-up', [$files, 'pickUp']);
    $router->post('/app/items/{uuid}/{action}', [$files, 'action']);
    $router->get('/app/trash/{slug}', [$files, 'trash']);
    $router->get('/app/groups/{uuid}', [$groups, 'show']);
    $router->post('/app/groups/{uuid}/{action}', [$groups, 'action']);

    // Sharing (staff)
    $router->get('/app/share/new', [$sharing, 'form']);
    $router->post('/app/share', [$sharing, 'create']);
    $router->get('/app/links', [$sharing, 'index']);
    $router->get('/app/links/{uuid}', [$sharing, 'show']);
    $router->post('/app/links/{uuid}/{action}', [$sharing, 'action']);
    $router->get('/app/shared', [$sharing, 'sharedWithMe']);
    $router->get('/app/guests', [$people, 'guests']);
    $router->post('/app/guests', [$people, 'createGuest']);
    $router->post('/app/guests/{uuid}/{action}', [$people, 'guestAction']);
    $router->post('/app/guest-lists', [$people, 'createGuestList']);
    $router->post('/app/guest-lists/{uuid}/{action}', [$people, 'guestListAction']);
    $router->get('/app/suggest', [$people, 'suggest']);
    $router->get('/app/lists', [$people, 'lists']);
    $router->post('/app/lists', [$people, 'createList']);
    $router->get('/app/lists/{uuid}', [$people, 'showList']);
    $router->post('/app/lists/{uuid}/{action}', [$people, 'listAction']);

    // Share links, as recipients see them. Never a file name or path in the URL.
    $router->get('/s/{token}', [$public, 'landing']);
    $router->get('/s/{token}/d/{item}', [$public, 'download']);
    $router->post('/s/{token}/send-code', [$public, 'sendCode']);
    $router->post('/s/{token}/code', [$public, 'checkCode']);
    $router->post('/s/{token}/unlock', [$public, 'unlock']);

    // Receiving (staff)
    $router->get('/app/requests', [$requests, 'index']);
    $router->get('/app/requests/new', [$requests, 'form']);
    $router->post('/app/requests/new', [$requests, 'create']);
    $router->get('/app/requests/{uuid}', [$requests, 'show']);
    $router->post('/app/requests/{uuid}/{action}', [$requests, 'action']);

    // Upload requests, as uploaders see them
    $router->get('/r/{token}', [$publicRequests, 'page']);
    $router->post('/r/{token}/send-code', [$publicRequests, 'sendCode']);
    $router->post('/r/{token}/code', [$publicRequests, 'checkCode']);
    $router->post('/r/{token}/done', [$publicRequests, 'done']);
    $router->post('/r/{token}/api/uploads', [$publicRequests, 'start']);
    $router->get('/r/{token}/api/uploads/{uuid}', [$publicRequests, 'status']);
    $router->add(['PUT'], '/r/{token}/api/uploads/{uuid}', [$publicRequests, 'chunk']);
    $router->post('/r/{token}/api/uploads/{uuid}/complete', [$publicRequests, 'complete']);
    $router->add(['DELETE'], '/r/{token}/api/uploads/{uuid}', [$publicRequests, 'abort']);

    // Internal JSON API for chunked uploads
    $router->post('/api/uploads', [$uploads, 'start']);
    $router->get('/api/uploads/{uuid}', [$uploads, 'status']);
    $router->add(['PUT'], '/api/uploads/{uuid}', [$uploads, 'chunk']);
    $router->post('/api/uploads/{uuid}/complete', [$uploads, 'complete']);
    $router->add(['DELETE'], '/api/uploads/{uuid}', [$uploads, 'abort']);

    $router->get('/account', [$account, 'show']);
    $router->post('/account/profile', [$account, 'updateProfile']);
    $router->post('/account/theme', [$account, 'saveTheme']);
    $router->post('/account/password', [$account, 'changePassword']);
    $router->get('/account/totp', [$account, 'totpForm']);
    $router->post('/account/totp', [$account, 'totpConfirm']);
    $router->post('/account/totp/remove', [$account, 'totpRemove']);
    $router->post('/account/recovery-codes', [$account, 'recoveryRegenerate']);
    $router->post('/account/tokens', [$account, 'createToken']);
    $router->post('/account/devices/forget', [$account, 'forgetDevices']);
    $router->post('/account/tokens/revoke', [$account, 'revokeToken']);

    // Administration
    $router->get('/admin', [$admin, 'dashboard']);
    $router->get('/admin/users', [$users, 'index']);
    $router->get('/admin/users/new', [$users, 'createForm']);
    $router->post('/admin/users/new', [$users, 'create']);
    $router->get('/admin/users/{uuid}', [$users, 'show']);
    $router->post('/admin/users/{uuid}', [$users, 'update']);
    $router->post('/admin/users/{uuid}/{action}', [$users, 'action']);
    $router->get('/admin/storages', [$storages, 'index']);
    $router->get('/admin/storages/{uuid}', [$storages, 'form']);
    $router->post('/admin/storages/{uuid}', [$storages, 'save']);
    $router->post('/admin/storages/{uuid}/test', [$storages, 'test']);
    $router->get('/admin/spaces', [$spaces, 'index']);
    $router->get('/admin/spaces/new', [$spaces, 'createForm']);
    $router->post('/admin/spaces/new', [$spaces, 'create']);
    $router->get('/admin/spaces/{uuid}', [$spaces, 'show']);
    $router->post('/admin/spaces/{uuid}', [$spaces, 'update']);
    $router->post('/admin/spaces/{uuid}/{action}', [$spaces, 'action']);
    $router->get('/admin/groups', [$groups, 'index']);
    $router->post('/admin/groups', [$groups, 'create']);
    $router->get('/admin/groups/{uuid}', [$groups, 'show']);
    $router->post('/admin/groups/{uuid}/{action}', [$groups, 'action']);
    $router->get('/admin/sso', [$sso, 'index']);
    $router->get('/admin/sso/{uuid}', [$sso, 'form']);
    $router->get('/admin/sso/{uuid}/certificate/{which}', [$sso, 'certificate']);
    $router->get('/admin/sso/{uuid}/rules/{rule}', [$sso, 'ruleForm']);
    $router->post('/admin/sso/{uuid}/rules/{rule}', [$sso, 'saveRule']);
    $router->post('/admin/sso/{uuid}', [$sso, 'save']);
    $router->post('/admin/sso/{uuid}/{action}', [$sso, 'action']);
    $router->get('/admin/settings', [$admin, 'settings']);
    $router->post('/admin/settings', [$admin, 'saveSettings']);
    $router->get('/admin/modules', [$admin, 'modules']);
    $router->post('/admin/modules/{id}', [$admin, 'toggleModule']);
    $router->get('/admin/audit', [$admin, 'audit']);
    $router->get('/admin/audit/export', [$admin, 'auditExport']);
    $router->post('/admin/audit/verify', [$admin, 'auditVerify']);
    $router->get('/admin/mail', [$admin, 'mail']);
    $router->post('/admin/mail/test', [$admin, 'mailTest']);
};
