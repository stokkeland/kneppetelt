<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Acting;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Cli\SpacePath;
use Kneppetelt\Core\App;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\FileService;
use Kneppetelt\Files\Policy;
use Kneppetelt\Files\UploadService;

/** `file:list` and `file:upload`, as the token's owner. */
final class FileCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'file';
    }

    public function description(): string
    {
        return 'Files (needs --token): file:list SPACE[/PATH], file:upload SPACE[/FOLDER] LOCAL-FILE';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt file:list SPACE[/PATH] [--json] --token=...
              php bin/kneppetelt file:upload SPACE[/FOLDER] LOCAL-FILE [--name=NAME] --token=...

            SPACE is the space's short name (slug), as in /app/spaces/SLUG. Uploads
            are virus-scanned like any other before anyone can download them.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        $acting = Acting::resolve($input, $app);
        $user = $acting->requireUser();
        $files = $app->services->get(FileService::class);
        [$space, $folder] = SpacePath::resolve($app, (string) $input->argument(1, ''));
        if ($folder !== null && !$folder->isFolder) {
            throw new UserError('files.error.not_found');
        }

        switch ($input->argument(0, '')) {
            case 'list':
                $rows = [];
                foreach ($files->listFolder($user, $space, $folder) as $item) {
                    $rows[] = [
                        'name' => $item->name, 'folder' => $item->isFolder, 'size' => $item->size,
                        'scan' => $item->scanStatus, 'modified' => $item->createdAt, 'id' => $item->uuid,
                        'expires' => $item->isFolder ? null : ($item->expiresAt ?? 'never'),
                    ];
                }
                if ($input->flag('json')) {
                    $output->json($rows);
                } else {
                    foreach ($rows as $row) {
                        $output->line(sprintf(
                            '%-10s %10s  %-10s  %s',
                            $row['folder'] ? 'folder' : $row['scan'],
                            $row['folder'] ? '' : UploadService::formatBytes($row['size']),
                            $row['folder'] ? '' : substr((string) $row['expires'], 0, 10),
                            $row['name'] . ($row['folder'] ? '/' : ''),
                        ));
                    }
                }

                return 0;

            case 'upload':
                $acting->requireWrite();
                $path = (string) $input->argument(2, '');
                if (!is_file($path) || !is_readable($path)) {
                    throw new UserError('cli.error.no_file');
                }
                if (!$files->policy()->can($user, Policy::UPLOAD, $space, $folder)) {
                    throw new UserError('files.error.forbidden');
                }
                $item = $this->upload($app, $user, $space, $folder, $path, (string) ($input->option('name') ?? basename($path)), $acting);
                $output->success(sprintf('Uploaded %s (%s), scan: %s', $item->name, UploadService::formatBytes($item->size), $item->scanStatus));

                return 0;

            default:
                $output->line($this->usage());

                return 2;
        }
    }

    /** Sends the file through the same chunked upload as the browser. */
    private function upload(
        App $app,
        \Kneppetelt\Users\User $user,
        \Kneppetelt\Files\Space $space,
        ?\Kneppetelt\Files\Item $folder,
        string $path,
        string $name,
        Acting $acting,
    ): \Kneppetelt\Files\Item {
        $uploads = $app->services->get(UploadService::class);
        $size = (int) filesize($path);
        $start = $uploads->start($user, $space, $folder, $name, $size);
        $in = fopen($path, 'rb') ?: throw new UserError('cli.error.no_file');
        try {
            $offset = 0;
            while ($offset < $size) {
                $chunk = (string) fread($in, max(1, $start['chunkBytes']));
                $stream = fopen('php://temp', 'w+b') ?: throw new \RuntimeException('No temp stream.');
                fwrite($stream, $chunk);
                rewind($stream);
                $offset = $uploads->append($user, $start['upload'], $offset, $stream);
                fclose($stream);
            }
        } catch (\Throwable $e) {
            $uploads->abort($user, $start['upload']);
            throw $e;
        } finally {
            fclose($in);
        }

        return $uploads->complete($user, $start['upload'], $acting->actor);
    }
}
