<?php

declare(strict_types=1);

namespace App\Enum;

enum LoginMethod: string
{
    case Both = 'both';
    case Password = 'password';
    case Passkey = 'passkey';
}
