<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\CleanupDdnsLogsCommand;
use App\Repository\DdnsLogRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class CleanupDdnsLogsCommandTest extends TestCase
{
    public function testInvalidRetentionNeverDeletesLogs(): void
    {
        $logs = $this->createMock(DdnsLogRepository::class);
        $logs->expects(self::never())->method('deleteOlderThan');
        $tester = new CommandTester(new CleanupDdnsLogsCommand($logs));

        foreach (['0', '-1', 'invalid', '1.5'] as $days) {
            self::assertSame(Command::INVALID, $tester->execute(['--days' => $days]));
        }
    }

    public function testDefaultRetentionIsNinetyDays(): void
    {
        $logs = $this->createMock(DdnsLogRepository::class);
        $logs->expects(self::once())->method('deleteOlderThan')
            ->with(self::callback(static fn (\DateTimeImmutable $cutoff): bool =>
                abs($cutoff->getTimestamp() - strtotime('-90 days')) < 5
            ))->willReturn(3);
        $tester = new CommandTester(new CleanupDdnsLogsCommand($logs));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }
}
