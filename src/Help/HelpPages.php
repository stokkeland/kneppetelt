<?php

declare(strict_types=1);

namespace Kneppetelt\Help;

use Kneppetelt\Users\User;

/**
 * The help pages: Markdown files in docs/help/, shown on the site under /help
 * and readable on GitHub as they are. Each starts with a header:
 *
 *     ---
 *     title: Sharing files
 *     audience: staff         (public, guest, staff or admin)
 *     section: sharing        (see SECTIONS)
 *     order: 20
 *     summary: One line for the index.
 *     ---
 *
 * People see the pages for their level and below: visitors without an
 * account see "public" pages, guests also "guest" pages, staff also "staff"
 * pages, and admins see everything.
 *
 * @phpstan-type Page array{name: string, title: string, audience: string, section: string, order: int, summary: string, body: string}
 */
final class HelpPages
{
    public const AUDIENCES = ['public' => 0, 'guest' => 1, 'staff' => 2, 'admin' => 3];

    /** Index order of sections. */
    public const SECTIONS = ['outside', 'basics', 'files', 'sharing', 'admin'];

    /** @var array<string, Page>|null */
    private ?array $pages = null;

    public function __construct(private readonly string $directory)
    {
    }

    public static function levelOf(?User $user): int
    {
        if ($user === null) {
            return self::AUDIENCES['public'];
        }

        return match (true) {
            $user->isAdmin() => self::AUDIENCES['admin'],
            $user->isCorp() => self::AUDIENCES['staff'],
            default => self::AUDIENCES['guest'],
        };
    }

    /** @return Page|null the page, whoever may see it */
    public function find(string $name): ?array
    {
        return $this->all()[$name] ?? null;
    }

    /** @param Page $page */
    public static function visibleTo(array $page, ?User $user): bool
    {
        return self::AUDIENCES[$page['audience']] <= self::levelOf($user);
    }

    /**
     * The pages $user may see, grouped by section in index order.
     *
     * @return array<string, list<Page>>
     */
    public function index(?User $user): array
    {
        $groups = array_fill_keys(self::SECTIONS, []);
        foreach ($this->all() as $page) {
            if (self::visibleTo($page, $user)) {
                $groups[$page['section']][] = $page;
            }
        }
        foreach ($groups as $section => $pages) {
            usort($pages, static fn (array $a, array $b): int => [$a['order'], $a['title']] <=> [$b['order'], $b['title']]);
            $groups[$section] = $pages;
        }

        return array_filter($groups, static fn (array $pages): bool => $pages !== []);
    }

    /** @return array<string, Page> */
    public function all(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }
        $this->pages = [];
        foreach (glob($this->directory . '/*.md') ?: [] as $file) {
            $name = basename($file, '.md');
            if (preg_match('/^[a-z0-9-]+$/', $name) !== 1) {
                continue;
            }
            $page = self::parse($name, (string) file_get_contents($file));
            if ($page !== null) {
                $this->pages[$name] = $page;
            }
        }

        return $this->pages;
    }

    /** @return Page|null null when the header is missing or invalid (e.g. a README) */
    public static function parse(string $name, string $text): ?array
    {
        if (preg_match('/^---\r?\n(.*?)\r?\n---\r?\n(.*)$/s', $text, $m) !== 1) {
            return null;
        }
        $meta = [];
        foreach (preg_split('/\r?\n/', $m[1]) ?: [] as $line) {
            if (preg_match('/^([a-z]+):\s*(.*)$/', $line, $kv) === 1) {
                $meta[$kv[1]] = trim($kv[2]);
            }
        }
        $audience = $meta['audience'] ?? '';
        $section = $meta['section'] ?? '';
        if (($meta['title'] ?? '') === '' || !isset(self::AUDIENCES[$audience]) || !in_array($section, self::SECTIONS, true)) {
            return null;
        }
        // The file's own "# Title" line is shown by the page template instead.
        $body = (string) preg_replace('/^\s*#\s+[^\n]*\n/', '', $m[2], 1);

        return [
            'name' => $name,
            'title' => $meta['title'],
            'audience' => $audience,
            'section' => $section,
            'order' => (int) ($meta['order'] ?? 100),
            'summary' => $meta['summary'] ?? '',
            'body' => $body,
        ];
    }
}
