<?php

declare(strict_types=1);

namespace Depfloy\Queue\Failed;

/**
 * Splits the stored `(string) $exception` into class, message and trace.
 *
 * PHP prints a chain innermost first: "Previous: …\n\nNext Outer: message in file:line\nStack
 * trace:\n…". The exception that failed the job is the last one. The class is only reported
 * when the text really starts with one, because an exception may override __toString() and
 * anything else there would be message text.
 */
final class ExceptionText
{
    private const CLASS_NAME = '[A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*';

    private const NEXT = "{main}\n\nNext ";

    private const TRACE = "\nStack trace:\n";

    public readonly ?string $class;

    public readonly ?string $message;

    public readonly ?string $trace;

    public function __construct(string $text)
    {
        $cut = strrpos($text, self::NEXT);
        $previous = $cut === false ? '' : substr($text, 0, $cut + strlen('{main}'));
        $outer = $cut === false ? $text : substr($text, $cut + strlen(self::NEXT));

        $traceAt = strrpos($outer, self::TRACE);
        $head = $traceAt === false ? $outer : substr($outer, 0, $traceAt);
        $stack = $traceAt === false ? '' : substr($outer, $traceAt + 1);
        $where = '';

        // " in /path/File.php:12" ends the head whenever PHP itself wrote the text.
        $inAt = strrpos($head, ' in ');

        if ($inAt !== false && preg_match('/:\d+$/', $head) === 1) {
            $where = substr($head, $inAt + 4);
            $head = substr($head, 0, $inAt);
        }

        $class = null;

        if (preg_match('/^(' . self::CLASS_NAME . ')(@anonymous[^:\n]*)?(?=: |$)/', $head, $match) === 1
            && (str_contains($match[1], '\\') || class_exists($match[1]))) {
            $class = $match[1] . (($match[2] ?? '') === '' ? '' : '@anonymous');
            $head = (string) substr($head, strlen($match[0]) + 2);
        }

        $trace = trim($where . ($where !== '' && $stack !== '' ? "\n" : '') . $stack);

        if ($previous !== '') {
            $trace .= "\n\nPrevious:\n" . $previous;
        }

        $this->class = $class;
        $this->message = $text === '' ? null : $head;
        $this->trace = $trace === '' ? null : $trace;
    }
}
