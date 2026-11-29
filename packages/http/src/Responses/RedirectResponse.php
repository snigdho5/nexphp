<?php

declare(strict_types=1);

namespace Nex\Http\Responses;

use InvalidArgumentException;
use Nex\Http\Response;

class RedirectResponse extends Response
{
    /**
     * @param string $url
     * @param int $status
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(string $url, int $status = 302, array $headers = [])
    {
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\r\n\0]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Invalid redirect URL.');
        }

        // Reject protocol-relative redirects (//evil.com) and non-HTTP schemes (javascript:, data:)
        if (str_starts_with($trimmed, '//')) {
            throw new InvalidArgumentException('Protocol-relative redirect URLs (//...) are not allowed.');
        }

        $parsedScheme = parse_url($trimmed, PHP_URL_SCHEME);
        if ($parsedScheme !== null && $parsedScheme !== false && !in_array(strtolower($parsedScheme), ['http', 'https'], true)) {
            throw new InvalidArgumentException("Unsafe redirect URL scheme: [{$parsedScheme}].");
        }

        if ($status < 300 || $status > 399) {
            throw new InvalidArgumentException("RedirectResponse status code must be 3xx, got {$status}.");
        }

        $headers['Location'] = $trimmed;
        parent::__construct(status: $status, headers: $headers, body: '');
    }
}
