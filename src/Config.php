<?php
// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);
namespace AkauntingMcp;

use RuntimeException;

final readonly class Config
{
    public function __construct(
        public string $akauntingUrl,
        public string $issuer,
        public string $resource,
        public string $oauthClientId,
        public string $oauthRedirectUri,
        public string $dataDir,
        public string $encryptionKey,
        public array $allowedHosts,
        public bool $allowLoopbackHttp = false,
        public ?string $publicResource = null,
        /** @var array<string,string> client ID => exact redirect URI, bound to $publicResource. */
        public array $publicClients = [],
        /** @var list<string> HTTPS prefixes a registered (RFC 7591) redirect URI must start with. */
        public array $registrationPrefixes = [],
    ) {}

    public static function fromEnvironment(): self
    {
        $base = rtrim(self::required('AKAUNTING_BASE_URL'), '/');
        $issuer = rtrim(self::required('MCP_OAUTH_ISSUER'), '/');
        $resource = self::required('MCP_RESOURCE_URI');
        $clientId = self::required('MCP_OAUTH_CLIENT_ID');
        $redirect = self::required('MCP_OAUTH_REDIRECT_URI');
        $dataDir = self::required('MCP_DATA_DIR');
        $keyFile = self::required('MCP_TOKEN_ENCRYPTION_KEY_FILE');
        $key = @file_get_contents($keyFile);
        if (!is_string($key) || ($decoded = base64_decode(trim($key), true)) === false || strlen($decoded) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('Invalid encryption key file');
        }
        $testInsecure = getenv('APP_ENV') === 'testing' && getenv('AKAUNTING_ALLOW_INSECURE_LOOPBACK') === 'true';
        self::validateOrigin($base, $testInsecure);
        self::validateOrigin($issuer);
        $path = (string) parse_url($issuer, PHP_URL_PATH);
        if (!preg_match('~^/[a-z0-9-]+$~D', $path) || $path === '/oauth') {
            throw new RuntimeException('OAuth issuer needs a dedicated path');
        }
        if (parse_url($issuer, PHP_URL_HOST) !== parse_url($base, PHP_URL_HOST) && getenv('MCP_ALLOW_SEPARATE_ISSUER_HOST') !== 'true') {
            throw new RuntimeException('OAuth issuer host must match Akaunting host unless explicitly configured');
        }
        if (!filter_var($resource, FILTER_VALIDATE_URL) || parse_url($resource, PHP_URL_SCHEME) !== 'https'
            || parse_url($resource, PHP_URL_USER) !== null || parse_url($resource, PHP_URL_PASS) !== null
            || parse_url($resource, PHP_URL_QUERY) !== null || parse_url($resource, PHP_URL_FRAGMENT) !== null) {
            throw new RuntimeException('Invalid MCP resource URL');
        }
        if (!filter_var($redirect, FILTER_VALIDATE_URL) || parse_url($redirect, PHP_URL_SCHEME) !== 'https'
            || parse_url($redirect, PHP_URL_USER) !== null || parse_url($redirect, PHP_URL_PASS) !== null) {
            throw new RuntimeException('Invalid OAuth redirect URI');
        }
        if (getenv('APP_ENV') === 'production') {
            $tunnelId = getenv('OPENAI_TUNNEL_ID');
            if (!is_string($tunnelId) || !preg_match('/^tunnel_(?:[a-z0-9]{4}_)?[a-z0-9]{32}$/D', $tunnelId)
                || $resource !== 'https://api.openai.com/v1/mcp/'.$tunnelId) {
                throw new RuntimeException('Production resource must match OpenAI Secure MCP Tunnel');
            }
        }
        [$publicResource, $publicClients] = self::publicProfile($issuer, $resource, $clientId);
        $prefixes = self::registrationPrefixes($publicResource);
        if (!is_dir($dataDir) && !mkdir($dataDir, 0700, true) && !is_dir($dataDir)) {
            throw new RuntimeException('Cannot create private data directory');
        }
        @chmod($dataDir, 0700);
        return new self($base, $issuer, $resource, $clientId, $redirect, $dataDir, $decoded,
            array_values(array_filter(array_map('trim', explode(',', getenv('MCP_ALLOWED_HOSTS') ?: 'localhost,127.0.0.1,nginx')))), $testInsecure,
            $publicResource, $publicClients, $prefixes);
    }

    /**
     * Optional dynamic registration for clients whose redirect URI is per user,
     * such as Gemini (https://oauth-redirect.googleusercontent.com/r/).
     *
     * @return list<string>
     */
    private static function registrationPrefixes(?string $publicResource): array
    {
        $value = trim((string) getenv('MCP_PUBLIC_OAUTH_REGISTRATION_PREFIXES'));
        if ($value === '') {
            return [];
        }
        if ($publicResource === null) {
            throw new RuntimeException('Dynamic registration needs the public MCP resource');
        }
        $prefixes = array_map('trim', explode(',', $value));
        foreach ($prefixes as $prefix) {
            $parts = parse_url($prefix);
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                || !preg_match('/^[a-z0-9.-]+$/D', (string) ($parts['host'] ?? ''))
                || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment'])
                || !preg_match('~^/(?:[A-Za-z0-9._-]+/)+$~D', (string) ($parts['path'] ?? ''))) {
                throw new RuntimeException('Registration prefixes must be https://host/path/');
            }
        }
        return $prefixes;
    }

    /**
     * Optional public resource; each client is bound to it only.
     *
     * @return array{0:?string,1:array<string,string>}
     */
    private static function publicProfile(string $issuer, string $tunnelResource, string $tunnelClient): array
    {
        $resource = trim((string) getenv('MCP_PUBLIC_RESOURCE_URI'));
        $clients = trim((string) getenv('MCP_PUBLIC_OAUTH_CLIENTS'));
        if ($resource === '' && $clients === '') {
            return [null, []];
        }
        if ($resource === '' || $clients === '') {
            throw new RuntimeException('Public MCP resource and its OAuth clients must be configured together');
        }
        $parts = parse_url($resource);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? null) !== parse_url($issuer, PHP_URL_HOST)
            || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !preg_match('~^/[a-z0-9-]+/mcp$~D', (string) ($parts['path'] ?? ''))
            || $parts['path'] === parse_url($issuer, PHP_URL_PATH).'/mcp'
            || $resource === $tunnelResource) {
            throw new RuntimeException('Public MCP resource must be /<segment>/mcp on the issuer HTTPS host');
        }
        $map = [];
        foreach (explode(',', $clients) as $entry) {
            $pair = explode('=', trim($entry), 2);
            if (count($pair) !== 2) {
                throw new RuntimeException('Public OAuth clients use client_id=redirect_uri entries');
            }
            [$id, $redirect] = array_map('trim', $pair);
            if (!preg_match('/^[A-Za-z0-9._-]{8,128}$/D', $id) || $id === $tunnelClient || isset($map[$id])) {
                throw new RuntimeException('Invalid or duplicate public OAuth client ID');
            }
            if (!self::validPublicRedirect($redirect)) {
                throw new RuntimeException('Public OAuth redirect must be exact HTTPS or loopback with a fixed port');
            }
            $map[$id] = $redirect;
        }
        return [$resource, $map];
    }

    private static function validPublicRedirect(string $redirect): bool
    {
        $parts = parse_url($redirect);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || !is_string($parts['host'] ?? null)
            || !str_starts_with((string) ($parts['path'] ?? ''), '/')) {
            return false;
        }
        if (($parts['scheme'] ?? '') === 'https') {
            return preg_match('/^[a-z0-9.-]+$/D', $parts['host']) === 1;
        }
        // RFC 8252 loopback redirect with a fixed port (Claude Code, Gemini CLI).
        return ($parts['scheme'] ?? '') === 'http'
            && in_array($parts['host'], ['localhost', '127.0.0.1'], true)
            && is_int($parts['port'] ?? null) && $parts['port'] >= 1024
            && in_array($parts['path'], ['/callback', '/oauth/callback'], true);
    }

    private static function validateOrigin(string $value, bool $allowLoopback = false): void
    {
        $parts = parse_url($value);
        $host = parse_url($value, PHP_URL_HOST);
        $scheme = parse_url($value, PHP_URL_SCHEME);
        if (!is_array($parts) || !is_string($host) || !preg_match('/^[a-z0-9.-]+$/iD', $host)
            || !is_string($scheme)
            || !in_array($scheme, ['https', ...($allowLoopback ? ['http'] : [])], true)
            || ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1'], true))
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== '' && !preg_match('~^/(?:[a-zA-Z0-9_-]+/?)*$~D', (string)$parts['path'])) {
            throw new RuntimeException('Invalid configured origin');
        }
    }

    private static function required(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException('Missing environment variable '.$name);
        }
        return trim($value);
    }
}
