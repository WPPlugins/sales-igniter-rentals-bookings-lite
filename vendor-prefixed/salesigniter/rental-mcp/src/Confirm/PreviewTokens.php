<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Confirm;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Error\ErrorCode;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Error\ToolError;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Port\Clock;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Port\NonceStore;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Port\PayloadStore;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Support\Json;

/**
 * Signed, single-use confirm tokens (PLAN-MCP §6.4), bound to the principal, the tool and its exact input, valid for
 * 10 minutes.
 *
 * - With a PayloadStore (0.6.0), the change waits on the server and the token is short: `c2.<id>.<signature>`,
 *   about 70 characters, the signature an HMAC-SHA256 over the id and the principal. A token from another
 *   principal fails its signature before the store is asked, so it can never use up someone else's change; the
 *   store hands a change back once.
 * - Without one, the token carries the input (`<payload>.<signature>`, version 1), so confirm_change needs nothing
 *   else; the input was the caller's own, so carrying it reveals nothing new. Such a token grows with the input
 *   (hundreds of characters; an AI can mistype it), so platforms give a store.
 */
final class PreviewTokens
{
    public const TTL = 600;

    /** The prefix of a short token (a change kept in a PayloadStore). */
    public const SHORT = 'c2';

    public function __construct(
        private readonly string $secret,
        private readonly Clock $clock,
        private readonly NonceStore $nonces,
        private readonly int $ttl = self::TTL,
        private readonly ?PayloadStore $payloads = null,
    ) {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('The confirm-token secret must be at least 32 bytes.');
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{token: string, expires_at: string}
     */
    public function issue(string $principal, string $tool, array $arguments, string $fingerprint): array
    {
        $now = $this->clock->now();
        $expires = $now->getTimestamp() + $this->ttl;
        if ($this->payloads !== null) {
            $id = Json::base64urlEncode(random_bytes(16));
            $kept = $this->payloads->keep($id, Json::encode([
                'v' => 2,
                'p' => hash('sha256', $principal),
                't' => $tool,
                'i' => $arguments,
                'f' => $fingerprint,
                'e' => $expires,
            ]), $expires);
            if (!$kept) {
                throw new \RuntimeException('The previewed change could not be kept for its confirmation.');
            }
            return ['token' => self::SHORT . '.' . $id . '.' . $this->shortSignature($id, $principal), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expires)];
        }
        $payload = Json::base64urlEncode(Json::encode([
            'v' => 1,
            'p' => hash('sha256', $principal),
            't' => $tool,
            'i' => $arguments,
            'f' => $fingerprint,
            'e' => $expires,
            'n' => bin2hex(random_bytes(16)),
        ]));
        $token = $payload . '.' . Json::base64urlEncode(hash_hmac('sha256', $payload, $this->secret, true));
        return ['token' => $token, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expires)];
    }

    /**
     * Checks and uses up a token. Throws ToolError(confirmation_required) when it is forged, expired, used, or
     * belongs to someone else.
     */
    public function redeem(string $token, string $principal): ConfirmPayload
    {
        if (str_starts_with($token, self::SHORT . '.')) {
            return $this->redeemShort($token, $principal);
        }
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            throw $this->refuse('The confirm_token is not valid.');
        }
        [$payload, $signature] = $parts;
        $expected = Json::base64urlEncode(hash_hmac('sha256', $payload, $this->secret, true));
        if (!hash_equals($expected, $signature)) {
            throw $this->refuse('The confirm_token is not valid.');
        }
        $raw = Json::base64urlDecode($payload);
        $data = null;
        if ($raw !== null) {
            try {
                $data = Json::decode($raw);
            } catch (\JsonException) {
                $data = null;
            }
        }
        if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_string($data['t'] ?? null) || !is_array($data['i'] ?? null)
            || !is_string($data['f'] ?? null) || !is_int($data['e'] ?? null) || !is_string($data['n'] ?? null) || !is_string($data['p'] ?? null)) {
            throw $this->refuse('The confirm_token is not valid.');
        }
        if (!hash_equals($data['p'], hash('sha256', $principal))) {
            throw $this->refuse('This confirm_token belongs to another user.');
        }
        if ($data['e'] < $this->clock->now()->getTimestamp()) {
            throw $this->refuse('The confirm_token has expired; preview the change again.');
        }
        if (!$this->nonces->consume($data['n'], $data['e'])) {
            throw $this->refuse('The confirm_token was already used; preview the change again.');
        }
        /** @var array<string, mixed> $arguments */
        $arguments = $data['i'];
        return new ConfirmPayload($data['t'], $arguments, $data['f'], $data['e']);
    }

    private function redeemShort(string $token, string $principal): ConfirmPayload
    {
        $parts = explode('.', $token);
        if ($this->payloads === null || count($parts) !== 3 || preg_match('/^[A-Za-z0-9_-]{22}$/', $parts[1]) !== 1) {
            throw $this->refuse('The confirm_token is not valid.');
        }
        if (!hash_equals($this->shortSignature($parts[1], $principal), $parts[2])) {
            throw $this->refuse('The confirm_token is not valid for this connection.');
        }
        $raw = $this->payloads->take($parts[1]);
        if ($raw === null) {
            throw $this->refuse('The confirm_token was already used or has expired; preview the change again.');
        }
        try {
            $data = Json::decode($raw);
        } catch (\JsonException) {
            $data = null;
        }
        if (!is_array($data) || ($data['v'] ?? null) !== 2 || !is_string($data['t'] ?? null) || !is_array($data['i'] ?? null)
            || !is_string($data['f'] ?? null) || !is_int($data['e'] ?? null) || !is_string($data['p'] ?? null)) {
            throw $this->refuse('The confirm_token is not valid.');
        }
        if (!hash_equals($data['p'], hash('sha256', $principal))) {
            throw $this->refuse('This confirm_token belongs to another user.');
        }
        if ($data['e'] < $this->clock->now()->getTimestamp()) {
            throw $this->refuse('The confirm_token has expired; preview the change again.');
        }
        /** @var array<string, mixed> $arguments */
        $arguments = $data['i'];
        return new ConfirmPayload($data['t'], $arguments, $data['f'], $data['e']);
    }

    private function shortSignature(string $id, string $principal): string
    {
        return Json::base64urlEncode(hash_hmac('sha256', self::SHORT . '.' . $id . '.' . hash('sha256', $principal), $this->secret, true));
    }

    private function refuse(string $message): ToolError
    {
        return new ToolError(ErrorCode::ConfirmationRequired, $message);
    }
}
