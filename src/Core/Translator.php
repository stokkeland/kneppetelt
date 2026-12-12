<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Looks up user-facing text by key, from lang/{locale}.php.
 *
 * v1 is English only, but all UI text goes through here so more languages
 * can be added later without touching templates.
 */
final class Translator
{
    /** @var array<string, string> */
    private array $messages;

    /** @param array<string, string> $messages */
    public function __construct(array $messages)
    {
        $this->messages = $messages;
    }

    public static function load(string $langDir, string $locale): self
    {
        $locale = preg_replace('/[^a-z_]/i', '', $locale) ?: 'en';
        $file = "{$langDir}/{$locale}.php";
        if (!is_file($file)) {
            $file = "{$langDir}/en.php";
        }
        $messages = is_file($file) ? require $file : [];

        return new self(is_array($messages) ? $messages : []);
    }

    /**
     * Returns the text for $key with `{name}` placeholders filled in. A missing
     * key returns the key itself, so gaps are visible rather than blank.
     *
     * @param array<string, string|int|float> $params
     */
    public function get(string $key, array $params = []): string
    {
        $text = $this->messages[$key] ?? $key;
        if ($params === []) {
            return $text;
        }

        $replace = [];
        foreach ($params as $name => $value) {
            $replace['{' . $name . '}'] = (string) $value;
        }

        return strtr($text, $replace);
    }
}
