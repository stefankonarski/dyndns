<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Value\ValidationResult;
use Symfony\Component\HttpFoundation\IpUtils;

class PublicIpValidator
{
    public function validatePublicIpv4(?string $ip): ValidationResult
    {
        $ip = null !== $ip ? trim($ip) : null;
        if (null === $ip || '' === $ip) {
            return ValidationResult::invalid('IPv4 fehlt.');
        }

        $isValid = false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)
            && !IpUtils::checkIp($ip, IpUtils::PRIVATE_SUBNETS);
        if (!$isValid) {
            return ValidationResult::invalid('IPv4 ist ungültig oder nicht öffentlich.');
        }

        return ValidationResult::valid();
    }

    public function validatePublicIpv6(?string $ip): ValidationResult
    {
        $ip = null !== $ip ? mb_strtolower(trim($ip)) : null;
        if (null === $ip || '' === $ip) {
            return ValidationResult::invalid('IPv6 fehlt.');
        }

        if (false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return ValidationResult::invalid('IPv6 ist ungültig.');
        }

        if (false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_GLOBAL_RANGE)
            || IpUtils::checkIp($ip, IpUtils::PRIVATE_SUBNETS)) {
            return ValidationResult::invalid('IPv6 ist reserviert oder nicht öffentlich.');
        }

        return ValidationResult::valid();
    }
}
