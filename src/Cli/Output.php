<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

/** Console output and prompts. Colors are used only on a real terminal. */
final class Output
{
    private bool $colors;

    /**
     * @param resource $out
     * @param resource $err
     * @param resource $in
     */
    public function __construct(
        private $out = STDOUT,
        private $err = STDERR,
        private $in = STDIN,
        private readonly bool $interactive = true,
    ) {
        $this->colors = function_exists('stream_isatty') && @stream_isatty($this->out)
            && (DIRECTORY_SEPARATOR === '/' || (function_exists('sapi_windows_vt100_support') && @sapi_windows_vt100_support($this->out)));
    }

    public function line(string $text = ''): void
    {
        fwrite($this->out, $text . PHP_EOL);
    }

    public function info(string $text): void
    {
        $this->line($this->color('36', $text));
    }

    public function success(string $text): void
    {
        $this->line($this->color('32', $text));
    }

    public function warn(string $text): void
    {
        $this->line($this->color('33', $text));
    }

    public function error(string $text): void
    {
        fwrite($this->err, $this->color('31', $text) . PHP_EOL);
    }

    /** @param array<array-key, mixed> $data */
    public function json(array $data): void
    {
        $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function status(string $status, string $label, string $message = ''): void
    {
        $tag = match ($status) {
            'ok' => $this->color('32', '[ OK ]'),
            'warn' => $this->color('33', '[WARN]'),
            'fail' => $this->color('31', '[FAIL]'),
            default => '[ -- ]',
        };
        $this->line(sprintf('%s %s%s', $tag, $label, $message === '' ? '' : ': ' . $message));
    }

    public function isInteractive(): bool
    {
        return $this->interactive && function_exists('stream_isatty') && @stream_isatty($this->in);
    }

    /** Asks a question. Returns $default when not interactive or on empty input. */
    public function ask(string $question, string $default = '', bool $secret = false): string
    {
        if (!$this->isInteractive()) {
            return $default;
        }

        $hint = $default !== '' && !$secret ? " [{$default}]" : '';
        fwrite($this->out, $this->color('36', $question) . $hint . ': ');

        $hide = $secret && DIRECTORY_SEPARATOR === '/';
        if ($hide) {
            shell_exec('stty -echo 2>/dev/null');
        }
        $answer = fgets($this->in);
        if ($hide) {
            shell_exec('stty echo 2>/dev/null');
            fwrite($this->out, PHP_EOL);
        }

        $answer = $answer === false ? '' : trim($answer);

        return $answer === '' ? $default : $answer;
    }

    private function color(string $code, string $text): string
    {
        return $this->colors ? "\033[{$code}m{$text}\033[0m" : $text;
    }
}
