<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Service/Auth/EmailLoginTicket.php';

use App\Service\Auth\EmailLoginTicket;

$failed = 0;

function expect_true(bool $ok, string $message) : void
{
    global $failed;
    if ($ok) {
        echo "OK  {$message}\n";
        return;
    }
    ++$failed;
    echo "FAIL {$message}\n";
}

$ticket = EmailLoginTicket::create();
expect_true(EmailLoginTicket::isLoginTicket($ticket), 'created ticket is recognized');
expect_true(!EmailLoginTicket::isLoginTicket(bin2hex(random_bytes(24))), 'email confirm token is not a login ticket');
expect_true(
    EmailLoginTicket::appCallbackUrl('dobrozal://auth/callback', 'abc') === 'dobrozal://auth/callback?email_ticket=abc',
    'callback url carries the login ticket',
);
expect_true(
    EmailLoginTicket::resolveAppBridge('academywrestling://auth/callback') === 'academywrestling://auth/callback',
    'academy bridge is allowed',
);
expect_true(
    EmailLoginTicket::resolveAppBridge('https://evil.example/steal') === 'dobrozal://auth/callback',
    'unknown bridge falls back to Dobrozal',
);

exit($failed === 0 ? 0 : 1);
