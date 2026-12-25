<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\PublicIpValidator;
use PHPUnit\Framework\TestCase;

final class PublicIpValidatorTest extends TestCase
{
    public function testOnlyPublicUnicastAddressesAreAccepted(): void
    {
        $validator = new PublicIpValidator();
        foreach (['192.0.2.1', '100.64.0.1', '224.0.0.1', '10.0.0.1'] as $ip) {
            self::assertFalse($validator->validatePublicIpv4($ip)->isValid(), $ip);
        }
        foreach (['::ffff:127.0.0.1', '0:0:0:0:0:0:0:1', 'ff02::1', '2001:db8::1', 'fe80::1', 'fc00::1'] as $ip) {
            self::assertFalse($validator->validatePublicIpv6($ip)->isValid(), $ip);
        }
        self::assertTrue($validator->validatePublicIpv4('1.1.1.1')->isValid());
        self::assertTrue($validator->validatePublicIpv6('2001:4860:4860::8888')->isValid());
    }
}
