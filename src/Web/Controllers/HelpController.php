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

    /** GET /help/img/{file}: a diagram from docs/help/img (docs/ itself is not web-reachable). */
    public function image(Request $request, App $app): Response
    {
        $file = (string) $request->param('file');
        $path = $app->root . '/docs/help/img/' . $file;
        if (preg_match('/^[a-z0-9-]+\.svg$/', $file) !== 1 || !is_file($path)) {
            throw HttpException::status(404);
        }

        return new Response((string) file_get_contents($path), 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'public, max-age=3600',
            // Shown with <img>, which never runs scripts; this keeps it so if opened directly.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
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
        $markdown = new Markdown(
            fn (string $name): string => $app->url->to('/help/' . $name),
            fn (string $file): string => $app->url->to('/help/img/' . $file),
        );

        return $app->render($request, 'help/page', [
            'title' => $page['title'],
            'page' => $page,
            'html' => $markdown->render($page['body']),
            'sections' => $pages->index($request->user),
        ]);
    }
}
