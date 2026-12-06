<?php

declare(strict_types=1);

namespace SWBackupIt\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use SWBackupIt\Core\Log\ErrorReport;
use SWBackupIt\Core\Log\Redactor;
use SWBackupIt\Core\Support\PhpFunctions;

final class ErrorReportTest extends TestCase
{
    public function testReportHasClassMessageRelativeLocationAndTraceWithoutArguments(): void
    {
        $report = ErrorReport::fromThrowable($this->errorWith('secret-argument'), dirname(__DIR__, 3));

        self::assertSame(\Error::class, $report->class);
        self::assertSame('Call to undefined function disk_free_space()', $report->message);
        self::assertSame('tests/Unit/Core/ErrorReportTest.php', $report->file);
        self::assertStringStartsWith('Error: Call to undefined function disk_free_space() (tests/Unit/Core/ErrorReportTest.php:', $report->summary());
        self::assertStringContainsString(self::class . '->errorWith()', $report->trace[0]);
        self::assertStringNotContainsString('secret-argument', $report->toText());
        self::assertSame($report->summary(), strtok($report->toText(), "\n"));
        self::assertSame(['class', 'message', 'file', 'line', 'trace', 'causes'], array_keys($report->toArray()));
    }

    public function testDefaultBasePathIsThePluginDirectory(): void
    {
        self::assertSame('tests/Unit/Core/ErrorReportTest.php', ErrorReport::fromThrowable(new \RuntimeException('x'))->file);
        self::assertSame(__FILE__, ErrorReport::fromThrowable(new \RuntimeException('x'), '/nowhere')->file);
    }

    public function testCausesAreRedactedAndBounded(): void
    {
        $previous = new \PDOException("SQLSTATE[HY000] [1045] connect mysql://root:hunter2@db password='hunter3'");
        $report = ErrorReport::fromThrowable(new \RuntimeException(str_repeat('a', 900) . "\n token=abc", 0, $previous));

        self::assertCount(1, $report->causes);
        self::assertStringStartsWith('PDOException: ', $report->causes[0]);
        self::assertStringNotContainsString('hunter2', $report->causes[0]);
        self::assertStringNotContainsString('hunter3', $report->causes[0]);
        self::assertSame(501, mb_strlen($report->message));
        self::assertStringContainsString('Caused by PDOException', $report->toText());
    }

    public function testRedactorMasksInlineSecrets(): void
    {
        self::assertSame(
            'password=[redacted]; Token: [redacted] api_key=[redacted] user=bob',
            Redactor::redactString('password=hunter2; Token: abc123 api_key="x y" user=bob'),
        );
        self::assertSame('pwd=[redacted]&x=1', Redactor::redactString('pwd=s3cret&x=1'));
    }

    public function testPhpFunctionsHonourDisableFunctions(): void
    {
        self::assertTrue(PhpFunctions::available('strlen'));
        self::assertFalse(PhpFunctions::available('swbi_no_such_function'));
        self::assertSame(['swbi_no_such_function'], PhpFunctions::unavailable(['strlen', 'swbi_no_such_function']));
        self::assertSame(['disk_free_space', 'exec'], PhpFunctions::disabled(' Disk_Free_Space, ,exec '));
        self::assertSame([], PhpFunctions::disabled(''));
    }

    private function errorWith(string $argument): \Error
    {
        unset($argument);

        return new \Error('Call to undefined function disk_free_space()');
    }
}
