<?php

declare(strict_types=1);

namespace App\Service\Auth;

/** Повтор SMS ещё рано или часовой лимит уже выбран. */
final class OtpCooldownException extends \DomainException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $retryAfterSec,
    ) {
        parent::__construct($errorCode);
    }
}
