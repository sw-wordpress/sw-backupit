<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Log;

use Throwable;

/**
 * Redacted, size-bounded description of an unexpected error for administrators (job log, failure report file).
 *
 * Contains class, message, location, stack frames (file, line, function; never arguments) and the chain of
 * previous exceptions. Paths below the base path are shown relative to it.
 */
final class ErrorReport
{
    private const MAX_FRAMES = 20;
    private const MAX_CAUSES = 5;
    private const MAX_MESSAGE = 500;

    /**
     * @param list<string> $trace
     * @param list<string> $causes
     */
    private function __construct(
        public readonly string $class,
        public readonly string $message,
        public readonly string $file,
        public readonly int $line,
        public readonly array $trace,
        public readonly array $causes,
    ) {
    }

    /** @param string|null $basePath Prefix removed from paths; defaults to the plugin directory. */
    public static function fromThrowable(Throwable $throwable, ?string $basePath = null): self
    {
        $base = rtrim($basePath ?? dirname(__DIR__, 4), '/') . '/';
        $trace = [];
        foreach (array_slice($throwable->getTrace(), 0, self::MAX_FRAMES) as $index => $frame) {
            $where = isset($frame['file']) ? self::path($frame['file'], $base) . ':' . ($frame['line'] ?? 0) : '[internal]';
            $trace[] = '#' . $index . ' ' . $where . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()';
        }
        $causes = [];
        for ($previous = $throwable->getPrevious(); $previous !== null && count($causes) < self::MAX_CAUSES; $previous = $previous->getPrevious()) {
            $causes[] = $previous::class . ': ' . self::message($previous) . ' (' . self::path($previous->getFile(), $base) . ':' . $previous->getLine() . ')';
        }

        return new self($throwable::class, self::message($throwable), self::path($throwable->getFile(), $base), $throwable->getLine(), $trace, $causes);
    }

    public function location(): string
    {
        return $this->file . ':' . $this->line;
    }

    /** One line, e.g. "Error: Call to undefined function disk_free_space() (packages/core/src/X.php:68)". */
    public function summary(): string
    {
        return $this->class . ': ' . $this->message . ' (' . $this->location() . ')';
    }

    /**
     * @return array{class: string, message: string, file: string, line: int, trace: list<string>, causes: list<string>}
     */
    public function toArray(): array
    {
        return [
            'class' => $this->class,
            'message' => $this->message,
            'file' => $this->file,
            'line' => $this->line,
            'trace' => $this->trace,
            'causes' => $this->causes,
        ];
    }

    public function toText(): string
    {
        $text = $this->summary() . "\n";
        foreach ($this->causes as $cause) {
            $text .= 'Caused by ' . $cause . "\n";
        }
        if ($this->trace !== []) {
            $text .= "Stack trace:\n  " . implode("\n  ", $this->trace) . "\n";
        }

        return $text;
    }

    private static function message(Throwable $throwable): string
    {
        $message = Redactor::redactString(trim(preg_replace('/\s+/', ' ', $throwable->getMessage()) ?? ''));

        return mb_strlen($message) > self::MAX_MESSAGE ? mb_substr($message, 0, self::MAX_MESSAGE) . '…' : $message;
    }

    private static function path(string $path, string $base): string
    {
        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }
}
