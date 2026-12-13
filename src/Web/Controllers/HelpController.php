<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Help\HelpPages;
use Kneppetelt\Help\Markdown;

/** /help: the user guide, showing each person the pages for their level. */
final class HelpController
{
    public function index(Request $request, App $app): Response
    {
        return $app->render($request, 'help/index', [
            'title' => $app->translator->get('help.title'),
            'sections' => $app->services->get(HelpPages::class)->index($request->user),
        ]);
    }

    public function page(Request $request, App $app): Response
    {
        $pages = $app->services->get(HelpPages::class);
        $page = $pages->find((string) $request->param('page'));
        if ($page === null) {
            throw HttpException::status(404);
        }
        if (!HelpPages::visibleTo($page, $request->user)) {
            // Signed out: sign in first. Signed in without the rights: the page does not exist for them.
            if ($request->user === null) {
                $app->requireUser($request);
            }
            throw HttpException::status(404);
        }
        $markdown = new Markdown(fn (string $name): string => $app->url->to('/help/' . $name));

        return $app->render($request, 'help/page', [
            'title' => $page['title'],
            'page' => $page,
            'html' => $markdown->render($page['body']),
            'sections' => $pages->index($request->user),
        ]);
    }
}
