<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\Exception\HetznerDnsException;
use App\Service\HetznerDnsClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class HetznerDnsClientTest extends TestCase
{
    public function testZoneMetadataAndRecordValues(): void
    {
        $http = new MockHttpClient([
            new JsonMockResponse(['zones' => [
                ['id' => [], 'name' => 'invalid'],
                ['id' => 42, 'name' => ' Example.Test ', 'ttl' => '120'],
            ]]),
            new JsonMockResponse(['rrsets' => [[
                'name' => 'WWW', 'type' => 'a',
                'records' => [['value' => []], ['value' => '192.0.2.1']],
            ]]]),
        ]);
        $client = new HetznerDnsClient($http, 'test');
        self::assertSame([['id' => '42', 'name' => 'example.test']], $client->listZones());
        $records = $client->listRecords('42');
        self::assertCount(1, $records);
        self::assertSame('www.example.test', $records[0]['name']);
        self::assertSame('A', $records[0]['type']);
        self::assertSame(120, $records[0]['ttl']);
        self::assertSame('192.0.2.1', $records[0]['value']);
    }

    public function testMalformedErrorUsesHttpStatus(): void
    {
        $http = new MockHttpClient(new JsonMockResponse(['error' => 'invalid'], ['http_code' => 403]));
        $this->expectException(HetznerDnsException::class);
        $this->expectExceptionMessage('HTTP 403');
        (new HetznerDnsClient($http, 'test'))->listZones();
    }

    public function testUnexpectedListIsRejected(): void
    {
        $http = new MockHttpClient(new JsonMockResponse([['id' => 42]]));
        $this->expectException(HetznerDnsException::class);
        (new HetznerDnsClient($http, 'test'))->listZones();
    }
}
