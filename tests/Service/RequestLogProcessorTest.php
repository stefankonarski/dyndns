<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\RequestLogProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class RequestLogProcessorTest extends TestCase
{
    public function testRouteContextKeepsOnlyTheUriWithoutQuery(): void
    {
        $record = new LogRecord(new \DateTimeImmutable(), 'request', Level::Info, 'Matched route', [
            'route' => 'app_public_update',
            'request_uri' => 'https://ddns.example.org/update?password=test&pass=test',
        ]);

        self::assertSame([
            'route' => 'app_public_update',
            'request_uri' => 'https://ddns.example.org/update',
        ], (new RequestLogProcessor())($record)->context);
    }
}
