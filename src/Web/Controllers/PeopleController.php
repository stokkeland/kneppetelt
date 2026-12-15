<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\RateLimiter;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Sharing\AddressBook;
use Kneppetelt\Sharing\GuestService;
use Kneppetelt\Sharing\RecipientListService;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;

/**
 * Guests and guest lists (/app/guests: admins and group managers) and
 * recipient lists (/app/lists: all staff).
 */
final class PeopleController
{
    public function guests(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $guests = $app->services->get(GuestService::class);
        $groups = $guests->manageableGroups($user);
        // Managers of no group have no guests to look after. Admins always get the
        // page: before any group exists, it explains that one is needed first.
        if ($groups === [] && !$user->isAdmin()) {
            throw HttpException::status(403);
        }

        return $app->render($request, 'guests/index', [
            'title' => $app->translator->get('guests.title'),
            'groups' => $groups,
            'guests' => $guests->guests($user),
            'lists' => $guests->lists($user),
        ]);
    }

    public function createGuest(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        try {
            $guest = $app->services->get(GuestService::class)->create(
                $user,
                $request->input('email'),
                $request->input('name'),
                $request->input('group'),
                $app->actor($request),
            );
            $app->session($request)->flash('success', 'guests.created', ['email' => $guest->email]);
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/app/guests');
    }

    /** disable, enable, resend-invite */
    public function guestAction(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $guests = $app->services->get(GuestService::class);
        $guest = $app->services->get(UserRepository::class)->findByUuid((string) $request->param('uuid')) ?? throw HttpException::status(404);
        $actor = $app->actor($request);

        try {
            match ((string) $request->param('action')) {
                'disable' => $guests->setDisabled($user, $guest, true, $actor),
                'enable' => $guests->setDisabled($user, $guest, false, $actor),
                'resend-invite' => $guests->resendInvite($user, $guest, $actor),
                'move' => $guests->move($user, $guest, $request->input('group'), $actor),
                default => throw HttpException::status(404),
            };
            $app->session($request)->flash('success', 'guests.saved');
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/app/guests');
    }

    public function createGuestList(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        try {
            $app->services->get(GuestService::class)->createList($user, $request->input('group'), $request->input('name'), $app->actor($request));
            $app->session($request)->flash('success', 'guests.saved');
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/app/guests');
    }

    /** add, remove, delete */
    public function guestListAction(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $guests = $app->services->get(GuestService::class);
        $list = (string) $request->param('uuid');
        $actor = $app->actor($request);

        try {
            match ((string) $request->param('action')) {
                'add' => $guests->addToList($user, $list, $request->input('email'), $actor),
                'remove' => $guests->removeFromList($user, $list, $request->input('user'), $actor),
                'delete' => $guests->deleteList($user, $list, $actor),
                default => throw HttpException::status(404),
            };
            $app->session($request)->flash('success', 'guests.saved');
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/app/guests');
    }

    // --- Recipient lists ----------------------------------------------------------

    public function lists(Request $request, App $app): Response
    {
        $this->staff($request, $app);

        return $app->render($request, 'lists/index', [
            'title' => $app->translator->get('lists.title'),
            'lists' => $app->services->get(RecipientListService::class)->all(),
        ]);
    }

    public function createList(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        try {
            $uuid = $app->services->get(RecipientListService::class)->create($user, $request->input('name'), $app->actor($request));

            return $app->redirect('/app/lists/' . $uuid);
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);

            return $app->redirect('/app/lists');
        }
    }

    public function showList(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $service = $app->services->get(RecipientListService::class);
        $list = $service->find((string) $request->param('uuid')) ?? throw HttpException::status(404);

        return $app->render($request, 'lists/show', [
            'title' => (string) $list['name'],
            'list' => $list,
            'entries' => $service->entries($list),
            'canEdit' => $service->canEdit($user, $list),
        ]);
    }

    /** import, remove, delete */
    public function listAction(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $service = $app->services->get(RecipientListService::class);
        $list = $service->find((string) $request->param('uuid')) ?? throw HttpException::status(404);
        $actor = $app->actor($request);
        $session = $app->session($request);

        try {
            switch ((string) $request->param('action')) {
                case 'import':
                    $text = $request->input('addresses');
                    $file = $_FILES['csv'] ?? null;
                    if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_string($file['tmp_name'] ?? null)) {
                        $text .= "\n" . (string) file_get_contents($file['tmp_name'], false, null, 0, 2 * 1024 * 1024);
                    }
                    $added = $service->import($user, $list, $text, $actor);
                    $session->flash('success', 'lists.imported', ['count' => $added]);
                    break;
                case 'remove':
                    $service->removeEntry($user, $list, $request->input('email'), $actor);
                    break;
                case 'delete':
                    $service->delete($user, $list, $actor);

                    return $app->redirect('/app/lists');
                default:
                    throw HttpException::status(404);
            }
        } catch (UserError $e) {
            $session->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/app/lists/' . $list['uuid']);
    }

    /** GET /app/suggest?for=accounts|emails|staff|guests&q=...[&list=uuid]: addresses for suggest.js. */
    public function suggest(Request $request, App $app): Response
    {
        // Not behind the sharing module: groups and upload requests use it too.
        $user = $app->requireUser($request);
        if (!$user->isCorp()) {
            throw HttpException::status(403);
        }
        // Plenty for typing, too few to copy the whole address book.
        if (!$app->services->get(RateLimiter::class)->hit('suggest:' . $user->id, 300, 300)) {
            throw HttpException::status(429);
        }
        try {
            $matches = $app->services->get(AddressBook::class)->suggest(
                $user,
                (string) $request->queryValue('for'),
                (string) $request->queryValue('q'),
                (string) $request->queryValue('list'),
            );
        } catch (UserError $e) {
            return Response::json(['error' => $app->translator->get($e->key, $e->params), 'code' => $e->key], 403);
        }

        return Response::json(['matches' => $matches])->setHeader('Cache-Control', 'no-store');
    }

    private function staff(Request $request, App $app): User
    {
        $user = $app->requireUser($request);
        $app->requireModule('feature.sharing');
        if (!$user->isCorp()) {
            throw HttpException::status(403);
        }

        return $user;
    }
}
