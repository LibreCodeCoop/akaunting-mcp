<?php
// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace AkauntingMcp\Tests;

use AkauntingMcp\Api;
use AkauntingMcp\Config;
use AkauntingMcp\OAuth;
use AkauntingMcp\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The optional direct HTTPS resource (for example Claude and Claude Code)
 * shares the personal OAuth broker and credential vault with the private
 * tunnel, but each client is bound to exactly one audience.
 */
final class PublicResourceBehaviorTest extends TestCase
{
    private const TUNNEL = 'https://api.openai.com/v1/mcp/tunnel_synthetic';
    private const PUBLIC = 'https://accounting.example.invalid/akaunting-mcp/mcp';
    private const WEB = 'claude-web-synthetic';
    private const WEB_REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    private const CODE = 'claude-code-synthetic';
    private const CODE_REDIRECT = 'http://localhost:33418/callback';
    private const GEMINI_PREFIX = 'https://oauth-redirect.googleusercontent.com/r/';
    private const GEMINI_REDIRECT = self::GEMINI_PREFIX.'user_bound_custom-mcp-0123456789abcdef';

    private string $sandbox;
    private Config $config;
    private Store $store;
    private OAuth $oauth;
    private string $verifier;

    protected function setUp(): void
    {
        $this->sandbox = sys_get_temp_dir().'/mcp-public-'.bin2hex(random_bytes(8));
        mkdir($this->sandbox,0700);
        $this->config = $this->config([self::WEB=>self::WEB_REDIRECT, self::CODE=>self::CODE_REDIRECT]);
        $this->store = new Store($this->config);
        $this->oauth = $this->broker($this->config);
        $this->verifier = str_repeat('B',43);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->sandbox,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach($items as $item){
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->sandbox);
    }

    private function config(array $publicClients, ?string $publicResource = self::PUBLIC, ?string $key = null,
        array $prefixes = [self::GEMINI_PREFIX]): Config
    {
        static $sharedKey = null;
        $sharedKey ??= random_bytes(32);
        return new Config(
            'https://accounting.example.invalid',
            'https://accounting.example.invalid/mcp-auth',
            self::TUNNEL,
            'synthetic-client',
            'https://chatgpt.com/connector/oauth/synthetic',
            $this->sandbox,
            $key ?? $sharedKey,
            ['localhost'],
            false,
            $publicClients === [] ? null : $publicResource,
            $publicClients,
            $publicClients === [] ? [] : $prefixes,
        );
    }

    private function broker(Config $config): OAuth
    {
        $upstream = new class($config) extends Api {
            public function get(string $email, string $password, string $path, array $query = []): array
            {
                $company = $email === 'second@example.invalid' ? 2 : 1;
                if (!in_array($email, ['reader@example.invalid','second@example.invalid'], true)
                    || $password !== 'synthetic-password'
                    || $path !== '/companies/'.$company.'/owner' || ($query['company_id'] ?? null) !== $company) {
                    throw new RuntimeException('Upstream identity or company rejected');
                }
                return [];
            }
        };
        return new OAuth($config,new Store($config),$upstream);
    }

    private function challenge(): string
    {
        return rtrim(strtr(base64_encode(hash('sha256',$this->verifier,true)),'+/','-_'),'=');
    }

    private function authorize(string $client, string $redirect, array $override = [],
        string $email = 'reader@example.invalid', int $company = 1): string
    {
        $params = array_replace([
            'response_type'=>'code','client_id'=>$client,'redirect_uri'=>$redirect,
            'resource'=>$client === 'synthetic-client' ? self::TUNNEL : self::PUBLIC,
            'scope'=>'mcp:read','code_challenge_method'=>'S256','code_challenge'=>$this->challenge(),
            'state'=>'synthetic-state-1234567890',
        ],$override);
        $params = array_filter($params, static fn(mixed $value): bool => $value !== null);
        $flow = $this->oauth->start($params,'synthetic-ip');
        $location = $this->oauth->login($flow['ticket'],$flow['csrf'],$flow['ticket'],
            $email,'synthetic-password',$company,'synthetic-ip');
        self::assertStringStartsWith($redirect.'?',$location);
        parse_str((string)parse_url($location,PHP_URL_QUERY),$values);
        return $values['code'];
    }

    private function exchange(string $client, string $redirect, string $code, array $override = []): array
    {
        return $this->oauth->token(array_filter(array_replace([
            'grant_type'=>'authorization_code','client_id'=>$client,'redirect_uri'=>$redirect,
            'code'=>$code,'code_verifier'=>$this->verifier,'resource'=>self::PUBLIC,
        ],$override), static fn(mixed $value): bool => $value !== null));
    }

    private static function claims(string $jwt): array
    {
        return json_decode(base64_decode(strtr(explode('.',$jwt)[1],'-_','+/')),true);
    }

    public static function directClients(): array
    {
        return [
            'Claude web/desktop' => [self::WEB, self::WEB_REDIRECT],
            'Claude Code loopback' => [self::CODE, self::CODE_REDIRECT],
        ];
    }

    #[DataProvider('directClients')]
    public function testDirectClientReceivesTokensOnlyForThePublicResource(string $client, string $redirect): void
    {
        $issued = $this->exchange($client,$redirect,$this->authorize($client,$redirect));
        self::assertSame(self::PUBLIC,self::claims($issued['access_token'])['aud']);
        self::assertSame($client,self::claims($issued['access_token'])['client_id']);
        $subject = $this->oauth->bearer('Bearer '.$issued['access_token'],self::PUBLIC);
        self::assertSame($this->store->subject('reader@example.invalid'),$subject);
        // The same token never opens the private tunnel resource.
        $this->expectException(RuntimeException::class);
        $this->oauth->bearer('Bearer '.$issued['access_token']);
    }

    public function testResourceIndicatorMayBeOmittedButNeverRetargeted(): void
    {
        $issued = $this->exchange(self::WEB,self::WEB_REDIRECT,
            $this->authorize(self::WEB,self::WEB_REDIRECT,['resource'=>null]),['resource'=>null]);
        self::assertSame(self::PUBLIC,self::claims($issued['access_token'])['aud']);

        $this->expectException(RuntimeException::class);
        $this->oauth->start([
            'response_type'=>'code','client_id'=>self::WEB,'redirect_uri'=>self::WEB_REDIRECT,
            'resource'=>self::TUNNEL,'scope'=>'mcp:read','code_challenge_method'=>'S256',
            'code_challenge'=>$this->challenge(),'state'=>'synthetic-state-1234567890',
        ],'synthetic-ip');
    }

    public function testChatGptTunnelFlowIsUnchangedAndCannotReachThePublicResource(): void
    {
        $code = $this->authorize('synthetic-client','https://chatgpt.com/connector/oauth/synthetic');
        $issued = $this->oauth->token([
            'grant_type'=>'authorization_code','client_id'=>'synthetic-client',
            'redirect_uri'=>'https://chatgpt.com/connector/oauth/synthetic',
            'code'=>$code,'code_verifier'=>$this->verifier,
        ]);
        self::assertSame(self::TUNNEL,self::claims($issued['access_token'])['aud']);
        self::assertSame($this->store->subject('reader@example.invalid'),
            $this->oauth->bearer('Bearer '.$issued['access_token']));
        $this->expectException(RuntimeException::class);
        $this->oauth->bearer('Bearer '.$issued['access_token'],self::PUBLIC);
    }

    public static function crossClientAttempts(): array
    {
        return [
            'web client with loopback callback' => [['client_id'=>self::WEB,'redirect_uri'=>self::CODE_REDIRECT]],
            'code client with another port' => [['client_id'=>self::CODE,'redirect_uri'=>'http://localhost:40000/callback']],
            'code client on 127.0.0.1 alias' => [['client_id'=>self::CODE,'redirect_uri'=>'http://127.0.0.1:33418/callback']],
            'web client with ChatGPT callback' => [['client_id'=>self::WEB,'redirect_uri'=>'https://chatgpt.com/connector/oauth/synthetic']],
            'unregistered dynamic client' => [['client_id'=>'dynamic-client-0001','redirect_uri'=>self::WEB_REDIRECT]],
            'write scope' => [['client_id'=>self::WEB,'redirect_uri'=>self::WEB_REDIRECT,'scope'=>'mcp:write']],
        ];
    }

    #[DataProvider('crossClientAttempts')]
    public function testUnregisteredClientRedirectOrScopeCannotStartLogin(array $override): void
    {
        $this->expectException(RuntimeException::class);
        $this->oauth->start(array_replace([
            'response_type'=>'code','resource'=>self::PUBLIC,'scope'=>'mcp:read',
            'code_challenge_method'=>'S256','code_challenge'=>$this->challenge(),
            'state'=>'synthetic-state-1234567890',
        ],$override),'synthetic-ip');
    }

    public function testCodesAndRefreshTokensAreBoundToTheIssuingClient(): void
    {
        $code = $this->authorize(self::WEB,self::WEB_REDIRECT);
        try {
            $this->exchange(self::CODE,self::CODE_REDIRECT,$code);
            self::fail('Another client must not redeem the code');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }
        $issued = $this->exchange(self::WEB,self::WEB_REDIRECT,$code);
        foreach (['synthetic-client',self::CODE] as $other) {
            try {
                $this->oauth->token(['grant_type'=>'refresh_token','client_id'=>$other,
                    'refresh_token'=>$issued['refresh_token']]);
                self::fail('Another client must not use the refresh token');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
        $rotated = $this->oauth->token(['grant_type'=>'refresh_token','client_id'=>self::WEB,
            'refresh_token'=>$issued['refresh_token']]);
        self::assertSame(self::PUBLIC,self::claims($rotated['access_token'])['aud']);
    }

    public function testUsersRemainIsolatedOnThePublicResource(): void
    {
        $first = $this->exchange(self::WEB,self::WEB_REDIRECT,$this->authorize(self::WEB,self::WEB_REDIRECT));
        $second = $this->exchange(self::WEB,self::WEB_REDIRECT,
            $this->authorize(self::WEB,self::WEB_REDIRECT,[],'second@example.invalid',2));
        $a = $this->oauth->bearer('Bearer '.$first['access_token'],self::PUBLIC);
        $b = $this->oauth->bearer('Bearer '.$second['access_token'],self::PUBLIC);
        self::assertNotSame($a,$b);
        self::assertSame(1,$this->store->load($a)['company_id']);
        self::assertSame(2,$this->store->load($b)['company_id']);
        // Revoking one person ends only that person's direct session.
        $this->store->revoke('second@example.invalid');
        self::assertSame($a,$this->oauth->bearer('Bearer '.$first['access_token'],self::PUBLIC));
        $this->expectException(RuntimeException::class);
        $this->oauth->bearer('Bearer '.$second['access_token'],self::PUBLIC);
    }

    public function testRemovingThePublicProfileInvalidatesItsTokensButNotTheTunnel(): void
    {
        $issued = $this->exchange(self::WEB,self::WEB_REDIRECT,$this->authorize(self::WEB,self::WEB_REDIRECT));
        $withoutProfile = $this->broker($this->config([]));
        foreach ([null,self::PUBLIC] as $resource) {
            try {
                $withoutProfile->bearer('Bearer '.$issued['access_token'],$resource);
                self::fail('Tokens of a removed client must not be accepted');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(RuntimeException::class);
        $withoutProfile->token(['grant_type'=>'refresh_token','client_id'=>self::WEB,
            'refresh_token'=>$issued['refresh_token']]);
    }

    public function testProtectedResourceMetadataNamesTheRequestedResource(): void
    {
        self::assertSame(self::PUBLIC,$this->oauth->protectedMetadata(self::PUBLIC)['resource']);
        self::assertSame(self::TUNNEL,$this->oauth->protectedMetadata()['resource']);
        self::assertSame([$this->config->issuer],$this->oauth->protectedMetadata(self::PUBLIC)['authorization_servers']);
    }

    public function testAuthorizationErrorsReturnOnlyToTheClientsOwnCallback(): void
    {
        $location = $this->oauth->authorizationError([
            'client_id'=>self::WEB,'redirect_uri'=>self::WEB_REDIRECT,'state'=>'synthetic-state-1234567890',
        ]);
        self::assertStringStartsWith(self::WEB_REDIRECT.'?error=invalid_request',$location);
        $this->expectException(RuntimeException::class);
        $this->oauth->authorizationError([
            'client_id'=>self::WEB,'redirect_uri'=>'https://attacker.example.invalid/cb','state'=>'synthetic-state-1234567890',
        ]);
    }

    public function testRegisteredGeminiClientGetsPublicTokensAndRefreshes(): void
    {
        self::assertSame('https://accounting.example.invalid/mcp-auth/register',
            $this->oauth->metadata()['registration_endpoint']);
        $client = $this->oauth->register(['redirect_uris'=>[
            'https://oauth-redirect-sandbox.googleusercontent.com/r/user_bound_custom-mcp-0123456789abcdef',
            self::GEMINI_REDIRECT,
        ]]);
        self::assertSame([self::GEMINI_REDIRECT],$client['redirect_uris']);
        self::assertSame('none',$client['token_endpoint_auth_method']);
        $id = $client['client_id'];
        $issued = $this->exchange($id,self::GEMINI_REDIRECT,$this->authorize($id,self::GEMINI_REDIRECT));
        self::assertSame(self::PUBLIC,self::claims($issued['access_token'])['aud']);
        self::assertSame($this->store->subject('reader@example.invalid'),
            $this->oauth->bearer('Bearer '.$issued['access_token'],self::PUBLIC));
        $refreshed = $this->oauth->token(['grant_type'=>'refresh_token','client_id'=>$id,
            'refresh_token'=>$issued['refresh_token']]);
        self::assertSame(self::PUBLIC,self::claims($refreshed['access_token'])['aud']);
    }

    public static function unsafeRegistrations(): array
    {
        return [
            'foreign host' => [['redirect_uris'=>['https://attacker.example.invalid/r/x']]],
            'prefix only' => [['redirect_uris'=>[self::GEMINI_PREFIX]]],
            'query' => [['redirect_uris'=>[self::GEMINI_REDIRECT.'?next=https://attacker.example.invalid']]],
            'dot segment' => [['redirect_uris'=>[self::GEMINI_PREFIX.'../../attacker']]],
            'no list' => [['redirect_uris'=>self::GEMINI_REDIRECT]],
        ];
    }

    #[DataProvider('unsafeRegistrations')]
    public function testRegistrationRefusesRedirectsOutsideTheConfiguredPrefixes(array $metadata): void
    {
        $this->expectException(RuntimeException::class);
        $this->oauth->register($metadata);
    }

    public function testRegisteredClientIdCannotBeForgedOrReusedWhenDisabled(): void
    {
        $id = $this->oauth->register(['redirect_uris'=>[self::GEMINI_REDIRECT]])['client_id'];
        $forged = explode('.',$id);
        $forged[1] = rtrim(strtr(base64_encode(self::GEMINI_PREFIX.'other'),'+/','-_'),'=');
        foreach ([
            [$this->oauth, implode('.',$forged), self::GEMINI_PREFIX.'other'],
            [$this->broker($this->config([self::WEB=>self::WEB_REDIRECT],prefixes: [])), $id, self::GEMINI_REDIRECT],
            [$this->broker($this->config([self::WEB=>self::WEB_REDIRECT],key: random_bytes(32))), $id, self::GEMINI_REDIRECT],
        ] as [$oauth, $client, $redirect]) {
            try {
                $oauth->start(['response_type'=>'code','client_id'=>$client,'redirect_uri'=>$redirect,
                    'scope'=>'mcp:read','code_challenge_method'=>'S256','code_challenge'=>$this->challenge(),
                    'state'=>'synthetic-state-1234567890'],'synthetic-ip');
                self::fail('A forged or disabled registration started a login');
            } catch (RuntimeException $e) {
                self::assertNotSame('A forged or disabled registration started a login',$e->getMessage());
            }
        }
        self::assertArrayNotHasKey('registration_endpoint',
            $this->broker($this->config([self::WEB=>self::WEB_REDIRECT],prefixes: []))->metadata());
    }
}
