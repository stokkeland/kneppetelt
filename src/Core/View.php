<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Renders plain-PHP templates from templates/.
 *
 * Templates receive their data as variables plus `$h`, a {@see ViewHelpers}
 * instance. All output must go through `$h->e()` unless it is already safe
 * HTML produced by another template.
 */
final class View
{
    /** @param array<string, mixed> $shared data passed to every template */
    public function __construct(
        private readonly string $templateDir,
        private readonly ViewHelpers $helpers,
        private array $shared = [],
    ) {
    }

    public function share(string $name, mixed $value): void
    {
        $this->shared[$name] = $value;
    }

    /**
     * Renders $template inside $layout (pass null for no layout). The layout
     * receives the rendered page as `$content`.
     *
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], ?string $layout = 'layout'): string
    {
        $data = array_merge($this->shared, $data);
        $content = $this->renderFile($template, $data);

        return $layout === null ? $content : $this->renderFile($layout, $data + ['content' => $content]);
    }

    /** @param array<string, mixed> $data */
    private function renderFile(string $template, array $data): string
    {
        $file = $this->resolve($template);
        $data['h'] = $this->helpers;
        // Templates call $partial('partials/pager', [...]) to render another template inline.
        $data['partial'] = fn (string $name, array $vars = []): string => $this->renderFile($name, $vars + $this->shared);

        ob_start();
        try {
            (static function (string $__file, array $__data): void {
                extract($__data, EXTR_SKIP);
                require $__file;
            })($file, $data);
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        return (string) ob_get_clean();
    }

    private function resolve(string $template): string
    {
        if (preg_match('#^[a-z0-9_/-]+$#', $template) !== 1 || str_contains($template, '..')) {
            throw new \InvalidArgumentException("Invalid template name: {$template}");
        }

        // Operator overrides in templates/custom/ win over the shipped templates.
        foreach (["{$this->templateDir}/custom/{$template}.php", "{$this->templateDir}/{$template}.php"] as $file) {
            if (is_file($file)) {
                return $file;
            }
        }

        throw new \RuntimeException("Template not found: {$template}");
    }
}
