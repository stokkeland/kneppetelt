<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/** Helpers available in every template as `$h`. */
final class ViewHelpers
{
    public function __construct(
        private readonly Url $url,
        private readonly Translator $translator,
    ) {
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
