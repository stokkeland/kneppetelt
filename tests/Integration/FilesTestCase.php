<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Files\FileService;
use Kneppetelt\Files\Item;
use Kneppetelt\Files\Policy;
use Kneppetelt\Files\Space;
use Kneppetelt\Files\SpaceService;
use Kneppetelt\Files\UploadService;
use Kneppetelt\Groups\GroupService;
use Kneppetelt\Scanning\ScanService;
use Kneppetelt\Storage\Drivers\LocalStorage;
use Kneppetelt\Storage\StorageService;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserService;

/**
 * A storage in a temp folder, a standard and a sensitive space, and one user
 * per role. Everyone is in "Team" (which "manager" manages, and which opens no
 * space) and in the group of their role, which opens both spaces.
 */
abstract class FilesTestCase extends IntegrationTestCase
{
    protected string $storageRoot;
    protected Space $standard;
    protected Space $sensitive;
    protected FakeScanner $scanner;

    /** @var array<string, User> admin, manager, contributor, sharer, viewer, owned_only, owned_only2, outsider */
    protected array $users = [];

    /** @var array<string, string> role => uuid of the group with that role in the spaces */
    protected array $roleGroups = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageRoot = str_replace('\\', '/', sys_get_temp_dir()) . '/knp-it-' . bin2hex(random_bytes(4));
        mkdir($this->storageRoot);

        $this->scanner = new FakeScanner();
        $this->app->services->get(ScanService::class)->useScanner($this->scanner);

        $cli = Actor::cli();
        $storage = $this->app->services->get(StorageService::class)->create('Test disk', 'local', ['root' => $this->storageRoot], $cli);
        $spaces = $this->app->services->get(SpaceService::class);
        $this->standard = $spaces->create(['name' => 'Standard', 'slug' => 'std', 'description' => '', 'storage_id' => $storage['id'],
            'root_path' => '', 'kind' => 'share', 'classification' => 'standard', 'quota_gb' => '1'], $cli);
        $this->sensitive = $spaces->create(['name' => 'Sensitive', 'slug' => 'sens', 'description' => '', 'storage_id' => $storage['id'],
            'root_path' => '', 'kind' => 'share', 'classification' => 'sensitive', 'quota_gb' => ''], $cli);

        $userService = $this->app->services->get(UserService::class);
        $this->users['admin'] = $userService->create('admin@example.test', 'Admin', 'admin', $cli, 'violet rocket meadow 9');
        $groups = $this->app->services->get(GroupService::class);
        $team = $groups->create('Team', '', $cli);
        $byRole = [];
        foreach (Policy::ROLES as $role) {
            $byRole[$role] = $groups->create('Files: ' . $role, '', $cli);
            $this->roleGroups[$role] = $byRole[$role]['uuid'];
            $spaces->grant($this->standard, $byRole[$role]['uuid'], $role, $cli);
            $spaces->grant($this->sensitive, $byRole[$role]['uuid'], $role, $cli);
        }
        foreach (['manager', 'contributor', 'sharer', 'viewer', 'owned_only', 'owned_only2', 'outsider'] as $name) {
            $this->users[$name] = $userService->create("{$name}@example.test", ucfirst($name), 'staff', $cli, 'violet rocket meadow 9');
            if ($name !== 'outsider') {
                $groups->setMember($this->users['admin'], $team, "{$name}@example.test", $name === 'manager' ? 'manager' : 'member', $cli);
                $groups->setMember($this->users['admin'], $byRole[rtrim($name, '2')], "{$name}@example.test", 'member', $cli);
            }
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->storageRoot) && is_dir($this->storageRoot)) {
            (new LocalStorage(dirname($this->storageRoot)))->deleteFolder(basename($this->storageRoot));
        }
    }

    protected function files(): FileService
    {
        return $this->app->services->get(FileService::class);
    }

    /** Uploads $content through the real chunked upload service. */
    protected function upload(string $who, Space $space, string $name, string $content, ?Item $parent = null): Item
    {
        $uploads = $this->app->services->get(UploadService::class);
        $user = $this->users[$who];
        $start = $uploads->start($user, $space, $parent, $name, strlen($content));
        $offset = 0;
        foreach ($content === '' ? [] : str_split($content, max(1, $start['chunkBytes'])) as $chunk) {
            $offset = $uploads->append($user, $start['upload'], $offset, $this->stream($chunk));
        }

        return $uploads->complete($user, $start['upload'], Actor::user($user));
    }

    protected function folder(string $who, Space $space, string $name, ?Item $parent = null): Item
    {
        return $this->files()->createFolder($this->users[$who], $space, $parent, $name, Actor::user($this->users[$who]));
    }

    protected function read(Item $item): string
    {
        $out = $this->stream();
        $this->files()->readTo($item, $out);
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
