<?php

declare(strict_types=1);

namespace App\Service;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

#[AsMonologProcessor(channel: 'request')]
final class RequestLogProcessor
{
    public function __invoke(LogRecord $record): LogRecord
    {
        // Symfony logs the matched URI before the controller authenticates the client.
        $context = $record->context;
        if (!is_string($context['request_uri'] ?? null)) {
            return $record;
        }

        $context['request_uri'] = explode('?', $context['request_uri'], 2)[0];

        return $record->with(context: $context);
    }
}
