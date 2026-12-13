<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * One browser session. Loaded and saved by {@see SessionManager}.
 *
 * `token` is the secret cookie value; only its keyed hash is stored. A user
 * counts as logged in only when `userId` is set AND `mfaPassed` is true.
 */
final class Session
{
    private bool $dirty = false;
    private bool $regenerate = false;
    private bool $destroyed = false;

    /** @param array<string, mixed> $data */
    public function __construct(
        private string $token,
        private ?int $userId,
        private bool $mfaPassed,
        private array $data,
        public readonly bool $isNew,
        public readonly \DateTimeImmutable $createdAt,
        public readonly \DateTimeImmutable $lastSeenAt,
    ) {
    }

    public function token(): string
    {
        return $this->token;
    }

    public function userId(): ?int
    {
        return $this->userId;
    }

    /** The fully authenticated user's id (password and MFA done), or null. */
    public function authenticatedUserId(): ?int
    {
        return $this->mfaPassed ? $this->userId : null;
    }

    public function mfaPassed(): bool
    {
        return $this->mfaPassed;
    }

    /**
     * Marks the session as belonging to $userId. A new session ID is issued, so
     * an ID planted before login (session fixation) becomes useless.
     */
    public function login(int $userId, bool $mfaPassed): void
    {
        $this->userId = $userId;
        $this->mfaPassed = $mfaPassed;
        $this->regenerate = true;
        $this->dirty = true;
        // Fresh CSRF token for the new privilege level.
        unset($this->data['csrf']);
    }

    public function logout(): void
    {
        $this->destroyed = true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
        $this->dirty = true;
    }

    public function remove(string $key): void
    {
        if (array_key_exists($key, $this->data)) {
            unset($this->data[$key]);
            $this->dirty = true;
        }
    }

    /** The CSRF token for forms, created on first use. */
    public function csrfToken(): string
    {
        $token = $this->data['csrf'] ?? null;
        if (!is_string($token) || $token === '') {
            $token = Crypto::token();
            $this->set('csrf', $token);
        }

        return $token;
    }

    public function validCsrf(?string $submitted): bool
    {
        $token = $this->data['csrf'] ?? null;

        return is_string($token) && $token !== '' && is_string($submitted) && hash_equals($token, $submitted);
    }

    /**
     * Adds a message shown once on the next page. $key is a lang key.
     *
     * @param array<string, string|int> $params
     */
    public function flash(string $type, string $key, array $params = []): void
    {
        $flash = (array) ($this->data['flash'] ?? []);
        $flash[] = ['type' => $type, 'key' => $key, 'params' => $params];
        $this->set('flash', $flash);
    }

    /** @return list<array{type: string, key: string, params: array<string, string|int>}> */
    public function takeFlash(): array
    {
        $stored = $this->data['flash'] ?? [];
        $this->remove('flash');

        // Session data comes back from JSON: keep only well-formed messages.
        $messages = [];
        foreach (is_array($stored) ? $stored : [] as $item) {
            if (!is_array($item) || !is_string($item['type'] ?? null) || !is_string($item['key'] ?? null)) {
                continue;
            }
            $params = [];
            foreach (is_array($item['params'] ?? null) ? $item['params'] : [] as $name => $value) {
                if (is_string($name) && (is_string($value) || is_int($value))) {
                    $params[$name] = $value;
                }
            }
            $messages[] = ['type' => $item['type'], 'key' => $item['key'], 'params' => $params];
        }

        return $messages;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return $this->data;
    }

    public function isDirty(): bool
    {
        return $this->dirty;
    }

    public function needsRegeneration(): bool
    {
        return $this->regenerate;
    }

    public function isDestroyed(): bool
    {
        return $this->destroyed;
    }

    /** Called by SessionManager after issuing a new ID. */
    public function regenerated(string $newToken): void
    {
        $this->token = $newToken;
        $this->regenerate = false;
    }
}
