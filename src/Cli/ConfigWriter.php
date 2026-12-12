<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

/** Writes config/local.php as readable PHP. */
final class ConfigWriter
{
    /** @param array<string, mixed> $values */
    public static function write(string $path, array $values): void
    {
        $php = "<?php\n\n"
            . "/**\n"
            . " * Local configuration, written by `bin/kneppetelt install` on " . gmdate('Y-m-d H:i') . " UTC.\n"
            . " *\n"
            . " * Contains secrets (database password, app key, token pepper): keep it\n"
            . " * private (mode 0640) and back it up separately. Without app.key, encrypted\n"
            . " * secrets in the database cannot be recovered. See config/defaults.php for\n"
            . " * every setting you can override here.\n"
            . " */\n\n"
            . "declare(strict_types=1);\n\n"
            . 'return ' . self::export($values) . ";\n";

        $tmp = $path . '.tmp';
        $old = umask(0o027);
        try {
            if (file_put_contents($tmp, $php, LOCK_EX) === false) {
                throw new \RuntimeException("Cannot write {$tmp}");
            }
            @chmod($tmp, 0o640);
            if (!rename($tmp, $path)) {
                throw new \RuntimeException("Cannot move {$tmp} to {$path}");
            }
        } finally {
            umask($old);
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    public static function export(mixed $value, int $depth = 0): string
    {
        if (!is_array($value)) {
            return var_export($value, true);
        }
        if ($value === []) {
            return '[]';
        }

        $pad = str_repeat('    ', $depth + 1);
        $list = array_is_list($value);
        $lines = [];
        foreach ($value as $key => $item) {
            $lines[] = $pad . ($list ? '' : var_export($key, true) . ' => ') . self::export($item, $depth + 1) . ',';
        }

        return "[\n" . implode("\n", $lines) . "\n" . str_repeat('    ', $depth) . ']';
    }
}
