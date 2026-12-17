<?php

declare(strict_types=1);

namespace App\Service\Notification;

use Psr\Log\LoggerInterface;

/**
 * Исходящая почта клуба через SMTP ящика info@gymroom.ru (Mail.ru).
 */
final class ClientEmailNotifier
{
    public function __construct(
        private readonly ?string $mailFrom = null,
        private readonly ?string $mailFromName = null,
        private readonly ?string $smtpHost = null,
        private readonly int $smtpPort = 25,
        private readonly ?string $smtpUser = null,
        private readonly ?string $smtpPassword = null,
        private readonly string $smtpEncryption = 'none',
        private readonly bool $enabled = true,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function send(string $to, string $subject, string $body, ?string $html = null): void
    {
        if (!$this->enabled) {
            return;
        }

        $to = trim($to);
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $from = $this->mailFrom ?: 'info@gymroom.ru';
        $fromName = $this->mailFromName ?: 'GymRoom';

        $host = trim((string) $this->smtpHost);
        if ($host === '') {
            $host = 'smtp.mail.ru';
        }
        $port = $this->smtpPort > 0 ? $this->smtpPort : 465;
        $enc = strtolower(trim($this->smtpEncryption));
        if ($enc === '') {
            $enc = 'ssl';
        }

        if ($this->sendViaSmtp($host, $port, $enc, $from, $fromName, $to, $subject, $body, $html)) {
            return;
        }

        $this->logger?->error('Outgoing mail failed', [
            'to' => $to,
            'subject' => $subject,
            'smtp_host' => $host,
        ]);
    }

    private function sendViaSmtp(
        string $host,
        int $port,
        string $encryption,
        string $from,
        string $fromName,
        string $to,
        string $subject,
        string $body,
        ?string $html = null,
    ): bool {
        $useSsl = in_array($encryption, ['ssl', 'smtps'], true);
        $useTls = in_array($encryption, ['tls', 'starttls'], true);
        $remote = $host . ':' . $port;
        $transport = $useSsl ? 'ssl://' . $remote : $remote;

        $socket = @stream_socket_client(
            $transport,
            $errno,
            $errstr,
            10,
            STREAM_CLIENT_CONNECT,
        );
        if (!\is_resource($socket)) {
            $this->logger?->warning('SMTP connection failed', [
                'host' => $host,
                'port' => $port,
                'error' => $errstr ?: (string) $errno,
            ]);

            return false;
        }

        try {
            $this->smtpExpect($socket, [220]);
            $ehloDomain = substr(strrchr($from, '@') ?: '@gymroom.ru', 1) ?: 'gymroom.ru';
            $this->smtpCommand($socket, 'EHLO ' . $ehloDomain, [250]);

            if ($useTls) {
                $this->smtpCommand($socket, 'STARTTLS', [220]);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('STARTTLS failed');
                }
                $this->smtpCommand($socket, 'EHLO ' . $ehloDomain, [250]);
            }

            $user = trim((string) $this->smtpUser);
            $password = (string) $this->smtpPassword;
            if ($user !== '' && $password !== '') {
                $this->smtpCommand($socket, 'AUTH LOGIN', [334]);
                $this->smtpCommand($socket, base64_encode($user), [334]);
                $this->smtpCommand($socket, base64_encode($password), [235]);
            }

            $this->smtpCommand($socket, 'MAIL FROM:<' . $from . '>', [250]);
            $this->smtpCommand($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
            $this->smtpCommand($socket, 'DATA', [354]);

            $domain = substr(strrchr($from, '@') ?: '@gymroom.ru', 1) ?: 'gymroom.ru';
            $messageId = sprintf('<%s@%s>', bin2hex(random_bytes(12)), $domain);
            $message = implode("\r\n", [
                'From: ' . $this->formatAddress($fromName, $from),
                'To: <' . $to . '>',
                'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
                'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
                'Message-ID: ' . $messageId,
                'MIME-Version: 1.0',
                'Auto-Submitted: auto-generated',
                $this->mimeBody($body, $html),
            ]);
            fwrite($socket, $message . "\r\n.\r\n");
            $this->smtpExpect($socket, [250]);
            $this->smtpCommand($socket, 'QUIT', [221]);

            return true;
        } catch (\Throwable $e) {
            $this->logger?->error('SMTP send failed', [
                'to' => $to,
                'subject' => $subject,
                'host' => $host,
                'error' => $e->getMessage(),
            ]);

            return false;
        } finally {
            fclose($socket);
        }
    }

    /** @param list<int> $codes */
    private function smtpCommand($socket, string $command, array $codes): void
    {
        fwrite($socket, $command . "\r\n");
        $this->smtpExpect($socket, $codes);
    }

    /** @param list<int> $codes */
    private function smtpExpect($socket, array $codes): void
    {
        $response = '';
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        $code = (int) substr(trim($response), 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new \RuntimeException('SMTP error: ' . trim($response));
        }
    }

    private function formatAddress(string $name, string $email): string
    {
        $safeName = str_replace(['"', "\r", "\n"], '', $name);

        return '"' . $safeName . '" <' . $email . '>';
    }

    private function mimeBody(string $text, ?string $html): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $html = $html !== null ? str_replace(["\r\n", "\r"], "\n", $html) : null;
        if ($html === null || trim($html) === '') {
            $payload = "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . str_replace("\n", "\r\n", $text);
        } else {
            $boundary = 'b' . bin2hex(random_bytes(8));
            $payload = 'Content-Type: multipart/alternative; boundary="' . $boundary . "\"\r\n\r\n"
                . '--' . $boundary . "\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n"
                . str_replace("\n", "\r\n", $text) . "\r\n"
                . '--' . $boundary . "\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n"
                . str_replace("\n", "\r\n", $html) . "\r\n"
                . '--' . $boundary . '--';
        }

        $lines = explode("\r\n", $payload);
        foreach ($lines as $i => $line) {
            if (str_starts_with($line, '.')) {
                $lines[$i] = '.' . $line;
            }
        }

        return implode("\r\n", $lines);
    }
}
