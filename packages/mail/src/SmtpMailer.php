<?php

declare(strict_types=1);

namespace Nex\Mail;

use InvalidArgumentException;
use Nex\Mail\Contracts\MailerInterface;
use RuntimeException;

/**
 * SMTP mailer using raw socket communication.
 *
 * For simple use cases. For production, use a provider adapter (Mailgun, SendGrid, SES).
 */
final class SmtpMailer implements MailerInterface
{
    public function __construct(
        private readonly string $host = 'localhost',
        private readonly int $port = 587,
        private readonly string $username = '',
        private readonly string $password = '',
        private readonly bool $tls = true,
        private readonly string $fromEmail = '',
        private readonly string $fromName = '',
        private readonly int $timeout = 10,
    ) {}

    public function send(Mailable $mail): void
    {
        $mail->build();

        if (empty($mail->getTo())) {
            throw new RuntimeException('Mail has no recipients. Call ->to() before sending.');
        }

        $from = $mail->getFrom();
        $fromEmail = $from['email'] !== '' ? $from['email'] : $this->fromEmail;
        $fromName = $from['name'] !== '' ? $from['name'] : $this->fromName;

        if ($fromEmail === '') {
            throw new RuntimeException('Mail has no sender. Set a from address or configure a default on the SmtpMailer.');
        }

        $safeFromEmail = $this->validateEnvelopeAddress($fromEmail);

        // Build validated envelope recipients (To + Cc + Bcc)
        $envelopeRecipients = [];
        foreach (array_merge($mail->getTo(), $mail->getCc(), $mail->getBcc()) as $recipient) {
            $envelopeRecipients[] = $this->validateEnvelopeAddress($recipient['email']);
        }
        $envelopeRecipients = array_values(array_unique($envelopeRecipients));

        // Build MIME message
        $boundary = 'nex_' . bin2hex(random_bytes(8));
        $headers = $this->buildHeaders($mail, $safeFromEmail, $fromName, $boundary);
        $body = $this->buildBody($mail, $boundary);

        // Connect and send via SMTP
        $socket = $this->connect();

        try {
            $this->smtpGreet($socket);
            $this->smtpStartTls($socket);
            $this->smtpAuth($socket);
            $this->smtpMailFrom($socket, $safeFromEmail);

            foreach ($envelopeRecipients as $address) {
                $this->smtpRcptTo($socket, $address);
            }

            // RFC 5322 requires CRLF CRLF blank line between headers and body
            $this->smtpData($socket, $headers . "\r\n\r\n" . $body);
            $this->smtpQuit($socket);
        } finally {
            fclose($socket);
        }
    }

    // -------------------------------------------------------------------------
    // MIME building
    // -------------------------------------------------------------------------

    private function buildHeaders(Mailable $mail, string $fromEmail, string $fromName, string $boundary): string
    {
        $fromEmail = $this->sanitizeHeader($fromEmail);
        $fromName = $this->escapeQuotedDisplayName($this->sanitizeHeader($fromName));

        $formatList = fn (array $recipients): string => implode(', ', array_map(
            fn ($r) => $r['name'] !== ''
                ? '"' . $this->escapeQuotedDisplayName($this->sanitizeHeader($r['name'])) . "\" <{$this->sanitizeHeader($r['email'])}>"
                : $this->sanitizeHeader($r['email']),
            $recipients,
        ));

        $lines = [
            "From: " . ($fromName !== '' ? "\"{$fromName}\" <{$fromEmail}>" : $fromEmail),
            "To: " . $formatList($mail->getTo()),
        ];

        if (!empty($mail->getCc())) {
            $lines[] = "Cc: " . $formatList($mail->getCc());
        }

        $lines[] = "Subject: " . $this->sanitizeHeader($mail->getSubject());
        $lines[] = "MIME-Version: 1.0";
        $lines[] = "Content-Type: multipart/alternative; boundary=\"{$boundary}\"";
        $lines[] = "Date: " . date('r');
        $lines[] = "Message-ID: <" . bin2hex(random_bytes(16)) . "@nex>";

        foreach ($mail->getHeaders() as $name => $value) {
            $safeName = $this->sanitizeHeader((string) $name);
            $safeValue = $this->sanitizeHeader((string) $value);
            $lines[] = "{$safeName}: {$safeValue}";
        }

        return implode("\r\n", $lines);
    }

    private function validateEnvelopeAddress(string $email): string
    {
        $trimmed = trim($email);
        if (
            $trimmed === ''
            || preg_match('/[\r\n\0<>]/', $trimmed) === 1
            || filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw new InvalidArgumentException("Invalid or unsafe SMTP envelope address: [{$email}]");
        }

        return $trimmed;
    }

    private function escapeQuotedDisplayName(string $name): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $name);
    }

    private function sanitizeHeader(string $value): string
    {
        return str_replace(["\r", "\n", "\0"], '', $value);
    }

    private function buildBody(Mailable $mail, string $boundary): string
    {
        $parts = [];

        if ($mail->getTextBody() !== '') {
            $parts[] = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n" . $mail->getTextBody();
        }

        if ($mail->getHtmlBody() !== '') {
            $parts[] = "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n" . $mail->getHtmlBody();
        }

        $parts[] = "--{$boundary}--";

        return implode("\r\n", $parts);
    }

    // -------------------------------------------------------------------------
    // SMTP protocol
    // -------------------------------------------------------------------------

    /** @return resource */
    private function connect(): mixed
    {
        // Use implicit TLS only for SMTPS port 465; port 587/25 negotiate STARTTLS after EHLO
        $scheme = ($this->tls && $this->port === 465) ? 'tls' : 'tcp';
        $socket = stream_socket_client(
            "{$scheme}://{$this->host}:{$this->port}",
            $errno,
            $errstr,
            $this->timeout,
        );

        if ($socket === false) {
            throw new RuntimeException("SMTP connection failed to {$this->host}:{$this->port} — {$errstr} (errno: {$errno})");
        }

        stream_set_timeout($socket, $this->timeout);

        return $socket;
    }

    /** @param resource $socket */
    private function smtpGreet(mixed $socket): void
    {
        $this->readResponse($socket, 220);
        $this->sendCommand($socket, "EHLO nex");
        $this->readResponse($socket, 250);
    }

    /** @param resource $socket */
    private function smtpStartTls(mixed $socket): void
    {
        if (!$this->tls || $this->port === 465) {
            return;
        }

        $this->sendCommand($socket, 'STARTTLS');
        $this->readResponse($socket, 220);

        $crypto = stream_socket_enable_crypto(
            $socket,
            true,
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        );

        if ($crypto !== true) {
            throw new RuntimeException("SMTP STARTTLS negotiation failed for {$this->host}:{$this->port}.");
        }

        $this->sendCommand($socket, 'EHLO nex');
        $this->readResponse($socket, 250);
    }

    /** @param resource $socket */
    private function smtpAuth(mixed $socket): void
    {
        if ($this->username === '') {
            return;
        }
        $this->sendCommand($socket, "AUTH LOGIN");
        $this->readResponse($socket, 334);
        $this->sendCommand($socket, base64_encode($this->username));
        $this->readResponse($socket, 334);
        $this->sendCommand($socket, base64_encode($this->password));
        $this->readResponse($socket, 235);
    }

    /** @param resource $socket */
    private function smtpMailFrom(mixed $socket, string $email): void
    {
        $this->sendCommand($socket, "MAIL FROM:<{$email}>");
        $this->readResponse($socket, 250);
    }

    /** @param resource $socket */
    private function smtpRcptTo(mixed $socket, string $email): void
    {
        $this->sendCommand($socket, "RCPT TO:<{$email}>");
        $this->readResponse($socket, 250);
    }

    /** @param resource $socket */
    private function smtpData(mixed $socket, string $message): void
    {
        $this->sendCommand($socket, "DATA");
        $this->readResponse($socket, 354);
        // Normalize CRLF endings and dot-stuff every line starting with '.'
        $normalized = preg_replace('/\r\n|\r|\n/', "\r\n", $message) ?? $message;
        $stuffed = preg_replace('/^\./m', '..', $normalized) ?? $normalized;
        fwrite($socket, $stuffed . "\r\n.\r\n");
        $this->readResponse($socket, 250);
    }

    /** @param resource $socket */
    private function smtpQuit(mixed $socket): void
    {
        $this->sendCommand($socket, "QUIT");
    }

    /** @param resource $socket */
    private function sendCommand(mixed $socket, string $command): void
    {
        fwrite($socket, $command . "\r\n");
    }

    /** @param resource $socket */
    private function readResponse(mixed $socket, int $expectedCode): string
    {
        $response = '';
        while ($line = fgets($socket, 512)) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }

        $code = (int) substr($response, 0, 3);
        if ($code !== $expectedCode) {
            throw new RuntimeException(
                "SMTP unexpected response (expected {$expectedCode}, got {$code}): " . trim($response)
            );
        }

        return $response;
    }
}
