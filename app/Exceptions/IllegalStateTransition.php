<?php

declare(strict_types=1);

namespace App\Exceptions;

use BackedEnum;

final class IllegalStateTransition extends DomainException
{
    public static function between(string $subject, BackedEnum $from, BackedEnum $to): self
    {
        return new self(sprintf(
            'A %s cannot move from "%s" to "%s".',
            $subject,
            (string) $from->value,
            (string) $to->value,
        ));
    }

    public function errorCode(): string
    {
        return 'illegal_state_transition';
    }
}
