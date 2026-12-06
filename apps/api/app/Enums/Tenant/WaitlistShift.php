<?php

declare(strict_types=1);

namespace App\Enums\Tenant;

enum WaitlistShift: string
{
    case MORNING = 'MORNING';
    case AFTERNOON = 'AFTERNOON';
    case ANY = 'ANY';

    public function label(): string
    {
        return match ($this) {
            self::MORNING => 'Manhã',
            self::AFTERNOON => 'Tarde',
            self::ANY => 'Qualquer',
        };
    }
}
