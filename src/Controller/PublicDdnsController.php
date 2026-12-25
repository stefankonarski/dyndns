<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\DdnsUpdateService;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class PublicDdnsController
{
    #[Route('/healthz', methods: ['GET'])]
    public function health(Connection $connection): Response
    {
        $connection->fetchOne('SELECT id FROM ddns_config LIMIT 1');

        return new Response('ok', headers: ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }

    #[Route(path: '/update', name: 'app_public_update', methods: ['GET'])]
    public function __invoke(Request $request, DdnsUpdateService $ddnsUpdateService): Response
    {
        $result = $ddnsUpdateService->handle($request);

        return new Response($result->getMessage(), $result->getHttpStatus(), [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}

