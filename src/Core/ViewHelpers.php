<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/** Helpers available in every template as `$h`. */
final class ViewHelpers
{
    private ?Session $session = null;

    /** The viewer's chosen time zone, or null to let the browser decide. */
    private ?\DateTimeZone $timezone = null;

    public function __construct(
        private readonly Url $url,
        private readonly Translator $translator,
    ) {
    }

    public function useTimezone(?string $timezone): void
    {
        try {
            $this->timezone = $timezone === null || $timezone === '' ? null : new \DateTimeZone($timezone);
        } catch (\Exception) {
            $this->timezone = null;
        }
    }

    public function useSession(?Session $session): void
    {
        $this->session = $session;
    }

    /** The hidden CSRF field every POST form must include. */
    public function csrf(): string
    {
        return '<input type="hidden" name="_csrf" value="' . $this->e($this->csrfToken()) . '">';
    }

    public function csrfToken(): string
    {
        return $this->session?->csrfToken() ?? '';
    }

    /** A byte count for people: "4.2 MB". */
    public function bytes(int $bytes): string
    {
        return $this->e(\Kneppetelt\Files\UploadService::formatBytes($bytes));
    }

    /**
     * A UTC 'Y-m-d H:i:s' value from the database, as a <time> element shown in
     * the viewer's time zone: the one chosen on their account page, or else the
     * browser's (assets/js/app.js converts it; without JavaScript it reads UTC).
     */
    public function datetime(?string $utc): string
    {
        if ($utc === null || $utc === '') {
            return '';
        }
        try {
            $time = new \DateTimeImmutable(substr($utc, 0, 19), new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return $this->e($utc);
        }
        $iso = $time->format('Y-m-d\TH:i:s\Z');

        if ($this->timezone !== null) {
            $local = $time->setTimezone($this->timezone);

            return '<time datetime="' . $iso . '" title="' . $this->e($time->format('Y-m-d H:i') . ' UTC') . '">'
                . $this->e($local->format('Y-m-d H:i T')) . '</time>';
        }

        return '<time datetime="' . $iso . '" data-local>' . $this->e($time->format('Y-m-d H:i') . ' UTC') . '</time>';
    }

    /** Escapes text for HTML content and attribute values. */
    public function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * Translated text, escaped for HTML.
     *
     * @param array<string, string|int|float> $params
     */
    public function t(string $key, array $params = []): string
    {
        return $this->e($this->translator->get($key, $params));
    }

    /**
     * Translated text WITHOUT HTML escaping: only for plain-text output such as
     * the text part of emails. Never use it in HTML.
     *
     * @param array<string, string|int|float> $params
     */
    public function text(string $key, array $params = []): string
    {
        return $this->translator->get($key, $params);
    }

    /**
     * An escaped app URL.
     *
     * @param array<string, scalar> $query
     */
    public function url(string $path = '/', array $query = []): string
    {
        return $this->e($this->url->to($path, $query));
    }

    /** An escaped URL for a static asset. */
    public function asset(string $path): string
    {
        return $this->e($this->url->asset($path));
    }
}
