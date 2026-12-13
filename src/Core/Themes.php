<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Finds the themes users may choose from.
 *
 * A theme is a folder in themes/ with `theme.css` and `manifest.json`
 * (`{"name": "Dark", "type": "dark"}`). The `themes.available` setting lists
 * which of them are offered. An optional themes/custom/custom.css is loaded
 * after every theme, for operator branding that survives upgrades.
 */
final class Themes
{
    public function __construct(private readonly string $themesDir)
    {
    }

    /**
     * The themes from $enabled that exist on disk, in the given order.
     *
     * @param array<mixed> $enabled from settings, so not trusted to be strings
     * @return array<string, array{id: string, name: string, type: string, css: string}>
     */
    public function available(array $enabled): array
    {
        $themes = [];
        foreach ($enabled as $id) {
            if (!is_string($id) || preg_match('/^[a-z0-9_-]+$/', $id) !== 1 || $id === 'custom') {
                continue;
            }
            $css = "{$this->themesDir}/{$id}/theme.css";
            if (!is_file($css)) {
                continue;
            }

            $manifest = [];
            $manifestFile = "{$this->themesDir}/{$id}/manifest.json";
            if (is_file($manifestFile)) {
                $decoded = json_decode((string) file_get_contents($manifestFile), true);
                $manifest = is_array($decoded) ? $decoded : [];
            }

            $themes[$id] = [
                'id' => $id,
                'name' => is_string($manifest['name'] ?? null) ? $manifest['name'] : ucfirst($id),
                'type' => ($manifest['type'] ?? 'light') === 'dark' ? 'dark' : 'light',
                'css' => "themes/{$id}/theme.css",
            ];
        }

        return $themes;
    }

    /** The operator's custom stylesheet path, if one exists. */
    public function customCss(): ?string
    {
        return is_file("{$this->themesDir}/custom/custom.css") ? 'themes/custom/custom.css' : null;
    }
}
