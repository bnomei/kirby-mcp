<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp;

use Bnomei\KirbyMcp\Mcp\Http\HttpAuthFactory;
use Bnomei\KirbyMcp\Mcp\Http\HttpOriginPolicy;
use Bnomei\KirbyMcp\Mcp\Http\HttpScopeMiddleware;
use Bnomei\KirbyMcp\Mcp\Http\HttpScopePolicy;
use Bnomei\KirbyMcp\Mcp\Subscription\FileNotificationBus;
use Bnomei\KirbyMcp\Mcp\Support\KirbyRuntimeContext;
use Bnomei\KirbyMcp\Mcp\Support\RuntimeCommandRunner;
use GuzzleHttp\Psr7\HttpFactory;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\MessageInterface;
use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Session\SessionStoreInterface;
use Mcp\Server\Transport\Http\Middleware\AuthorizationMiddleware;
use Mcp\Server\Transport\Http\Middleware\ProtocolVersionMiddleware;
use Mcp\Server\Transport\Http\Middleware\ProtectedResourceMetadataMiddleware;
use Mcp\Server\Transport\Http\MiddlewareRequestHandler;
use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;
use Mcp\Server\Transport\Http\OAuth\ProtectedResourceMetadata;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\Uid\Uuid;

final class HttpMcpHandler
{
    private const SESSION_HEADER = 'Mcp-Session-Id';

    /**
     * @param list<string> $allowedOrigins
     */
    public function __construct(
        private readonly ServerFactory $serverFactory,
        private readonly SessionStoreInterface $sessionStore,
        private readonly string $path = '/mcp',
        private readonly ?ResponseFactoryInterface $responseFactory = null,
        private readonly ?StreamFactoryInterface $streamFactory = null,
        private readonly ?string $sharedToken = null,
        private readonly array $allowedOrigins = [],
        private readonly int $sseMaxSeconds = 300,
        private readonly int $ssePollIntervalMicros = 100000,
        private readonly ?AuthorizationTokenValidatorInterface $tokenValidator = null,
        private readonly ?ProtectedResourceMetadata $protectedResourceMetadata = null,
        private readonly ?HttpScopePolicy $scopePolicy = null,
        private readonly ?string $projectRoot = null,
        private readonly bool $useKirbyUser = false,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $responseFactory = $this->responseFactory ?? new HttpFactory();
        $streamFactory = $this->streamFactory ?? new HttpFactory();

        $originResponse = $this->validateOrigin($request, $responseFactory, $streamFactory);
        if ($originResponse instanceof ResponseInterface) {
            return $originResponse;
        }

        try {
            $metadata = $this->protectedResourceMetadata($request);
        } catch (\InvalidArgumentException) {
            return $this->withCorsHeaders($responseFactory->createResponse(400)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($streamFactory->createStream($this->encodeError('Invalid MCP resource URL.'))), $request);
        }
        if ($metadata !== null && $this->isProtectedResourceMetadataRequest($request, $metadata)) {
            return (new MiddlewareRequestHandler([
                new ProtectedResourceMetadataMiddleware($metadata, $responseFactory, $streamFactory),
            ], static fn (): ResponseInterface => $responseFactory->createResponse(404)))->handle($request);
        }

        if (!in_array($request->getUri()->getPath(), [$this->path, $this->path . '/upload'], true)) {
            return $this->withCorsHeaders($responseFactory->createResponse(404)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($streamFactory->createStream($this->encodeError('MCP endpoint not found.'))), $request);
        }

        $queryCredentialResponse = $this->rejectQueryCredentials($request, $responseFactory, $streamFactory);
        if ($queryCredentialResponse instanceof ResponseInterface) {
            return $this->withCorsHeaders($queryCredentialResponse, $request);
        }

        if ($request->getMethod() === 'OPTIONS') {
            return $this->withCorsHeaders($responseFactory->createResponse(204), $request);
        }

        if ($metadata === null) {
            $authorization = $request->getHeaderLine('Authorization');
            $result = AuthorizationResult::unauthorized();
            if (preg_match('/^Bearer(?: |$)/i', $authorization)) {
                $result = preg_match('/^Bearer +([A-Za-z0-9\-._~+\/]+=*) *$/i', $authorization, $matches)
                    ? $this->authorizationTokenValidator()->validate($matches[1])
                    : AuthorizationResult::badRequest();
            }
            $token = $result->getAccessToken();
            if (!$result->isAllowed() || $token === null) {
                $challenge = 'Bearer';
                if ($result->getError() !== null) {
                    $challenge .= ' error="' . $result->getError() . '"';
                }

                return $this->withCorsHeaders($this->withStructuredAuthErrorBody(
                    $responseFactory->createResponse($result->getStatusCode())->withHeader('WWW-Authenticate', $challenge),
                    $streamFactory,
                ), $request);
            }
            $request = $request->withAttribute(AccessToken::class, $token);
        }

        $middleware = $metadata === null ? [] : [
            new AuthorizationMiddleware($this->authorizationTokenValidator(), $metadata, responseFactory: $responseFactory, streamFactory: $streamFactory),
        ];
        $handler = new MiddlewareRequestHandler([
            ...$middleware,
            ...($request->getUri()->getPath() === $this->path . '/upload' ? [] : [new HttpScopeMiddleware($this->scopePolicy ?? new HttpScopePolicy(), $responseFactory, $streamFactory)]),
        ], fn (ServerRequestInterface $request): ResponseInterface => $this->handleAuthorizedRequest(
            $request,
            $responseFactory,
            $streamFactory,
        ));

        $response = $handler->handle($request);

        return $this->withCorsHeaders($this->withStructuredAuthErrorBody($response, $streamFactory), $request);
    }

    private function handleAuthorizedRequest(
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
    ): ResponseInterface {
        $oauthUserId = null;
        $permissions = null;
        if ($this->useKirbyUser) {
            $token = $request->getAttribute(AccessToken::class);
            $oauthUserId = $token instanceof AccessToken ? $token->getSubject() : null;
            if (!is_string($oauthUserId) || trim($oauthUserId) === '' || str_contains($oauthUserId, "\0")) {
                return $responseFactory->createResponse(401)
                    ->withHeader('WWW-Authenticate', 'Bearer error="invalid_token"');
            }
            try {
                $result = (new RuntimeCommandRunner(new KirbyRuntimeContext(new ProjectContext(oauthUserId: $oauthUserId))))
                    ->runMarkedJson('mcp/permissions.php', ['mcp:permissions']);
                $values = $result->payload['permissions'] ?? null;
                if (($result->payload['ok'] ?? false) !== true || !is_array($values)) {
                    return $this->permissionDenied($responseFactory, $streamFactory);
                }
                $permissions = new Permissions(array_map(static fn (mixed $value): bool => $value === true, $values));
            } catch (\Throwable) {
                return $this->permissionDenied($responseFactory, $streamFactory);
            }
            if (!$permissions->allows('access')) {
                return $this->permissionDenied($responseFactory, $streamFactory);
            }
            if ($request->getMethod() === 'POST' && $request->getUri()->getPath() === $this->path) {
                $body = $request->getBody()->__toString();
                $request->getBody()->rewind();
                $payload = json_decode($body, true);
                if (is_array($payload)) {
                    foreach (array_is_list($payload) ? $payload : [$payload] as $message) {
                        if (is_array($message) && !$permissions->request($message)) {
                            return $this->permissionDenied($responseFactory, $streamFactory);
                        }
                    }
                }
            }
        }

        if ($request->getUri()->getPath() === $this->path . '/upload') {
            $scopeError = (new HttpScopeMiddleware($this->scopePolicy ?? new HttpScopePolicy(), $responseFactory, $streamFactory))
                ->checkScopes($request, [Http\HttpAuthScopes::WRITE]);
            if ($scopeError !== null) {
                return $scopeError;
            }
            if ($permissions !== null && !$permissions->tool('kirby_upload_file')) {
                return $this->permissionDenied($responseFactory, $streamFactory);
            }
            return $this->upload($request, $oauthUserId, $responseFactory, $streamFactory);
        }

        if ($request->getMethod() === 'GET') {
            return $this->handleGetRequest($request, $responseFactory, $streamFactory, $permissions);
        }

        $sessionId = $this->sessionIdFromRequest($request, $responseFactory, $streamFactory);
        if ($sessionId instanceof ResponseInterface) {
            return $sessionId;
        }

        if ($request->getMethod() === 'DELETE' && $sessionId instanceof Uuid && !$this->sessionStore->exists($sessionId)) {
            return $this->sessionNotFoundResponse($responseFactory, $streamFactory);
        }

        $transport = new StreamableHttpTransport(
            request: $request,
            responseFactory: $responseFactory,
            streamFactory: $streamFactory,
            middleware: [],
        );

        $bus = $this->notificationBus();
        $response = $this->serverFactory->create(
            $this->sessionStore,
            notificationBus: $bus,
            subscriptionLifetime: $this->sseMaxSeconds,
            requireInit: false,
            oauthUserId: $oauthUserId,
            permissions: $permissions,
            uploadUrl: (string)$request->getUri()->withPath($this->path . '/upload')->withQuery('')->withFragment(''),
        )->run($transport);
        if (str_starts_with($response->getHeaderLine('Content-Type'), 'text/event-stream')) {
            $bus?->prepareStream();
        }

        return $response;
    }

    private function upload(ServerRequestInterface $request, ?string $userId, ResponseFactoryInterface $responses, StreamFactoryInterface $streams): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return $responses->createResponse(405)->withHeader('Allow', 'POST, OPTIONS');
        }
        $source = null;
        try {
            $context = new ProjectContext(oauthUserId: $userId);
            $ticket = (new Http\UploadTickets($context->projectRoot()))->claim($request->getHeaderLine('X-Kirby-Upload-Ticket'), $userId);
            $bus = $this->notificationBus();
            $bus?->activate();
            $tools = new Tools\NativeContentTools($context, $bus);
            $preview = $tools->run($ticket['input']);
            if (($preview['ok'] ?? false) !== true || $preview !== $ticket['preview']) {
                throw new \RuntimeException('Upload policy or destination changed; request a new ticket.');
            }
            $source = tempnam(sys_get_temp_dir(), 'kirby-upload-');
            if ($source === false) {
                throw new \RuntimeException('Unable to stage upload.');
            }
            $out = fopen($source, 'wb');
            if ($out === false) {
                throw new \RuntimeException('Unable to stage upload.');
            }
            try {
                $size = 0;
                while (!$request->getBody()->eof()) {
                    $chunk = $request->getBody()->read(65536);
                    $size += strlen($chunk);
                    if ($size > $ticket['preview']['maxBytes']) {
                        throw new \RuntimeException('Upload exceeds ticket byte limit.');
                    }
                    if (fwrite($out, $chunk) !== strlen($chunk)) {
                        throw new \RuntimeException('Unable to stage upload.');
                    }
                }
            } finally {
                fclose($out);
            }
            $payload = $tools->run($ticket['input'] + ['source' => $source, 'expectedUpload' => $ticket['preview']]);
            $status = ($payload['ok'] ?? false) === true ? 201 : 400;
        } catch (\Throwable $e) {
            $payload = ['ok' => false, 'message' => $e->getMessage()];
            $status = 400;
        } finally {
            if (is_string($source)) {
                @unlink($source);
            }
        }
        return $responses->createResponse($status)->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')->withBody($streams->createStream(json_encode($payload, JSON_THROW_ON_ERROR)));
    }

    private function permissionDenied(ResponseFactoryInterface $responses, StreamFactoryInterface $streams): ResponseInterface
    {
        return $responses->createResponse(403)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($streams->createStream($this->encodeError('Kirby MCP permission denied. Check the user role and installed runtime/plugin adapter.')));
    }

    private function authorizationTokenValidator(): AuthorizationTokenValidatorInterface
    {
        if ($this->tokenValidator instanceof AuthorizationTokenValidatorInterface) {
            return $this->tokenValidator;
        }

        if ($this->sharedToken !== null && $this->sharedToken !== '') {
            return (new HttpAuthFactory())->sharedTokenValidator($this->sharedToken);
        }

        return new class () implements AuthorizationTokenValidatorInterface {
            public function validate(string $accessToken): AuthorizationResult
            {
                return AuthorizationResult::unauthorized('invalid_token', 'No HTTP token validator is configured.');
            }
        };
    }

    private function protectedResourceMetadata(ServerRequestInterface $request): ?ProtectedResourceMetadata
    {
        if ($this->protectedResourceMetadata instanceof ProtectedResourceMetadata) {
            return $this->protectedResourceMetadata;
        }

        $uri = $request->getUri();
        $authority = $uri->getAuthority();
        if ($authority === '' || $uri->getUserInfo() !== '') {
            throw new \InvalidArgumentException('Invalid resource authority.');
        }

        // Additional 127/8 shared-token endpoints intentionally omit OAuth discovery.
        $host = $uri->getHost();
        if ($this->sharedToken !== null && $this->sharedToken !== ''
            && !$this->useKirbyUser && $uri->getScheme() === 'http'
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && str_starts_with($host, '127.') && $host !== '127.0.0.1') {
            return null;
        }

        return (new HttpAuthFactory())->metadata(
            issuer: $uri->getScheme() . '://' . $authority,
            resource: $uri->getScheme() . '://' . $authority . $this->path,
        );
    }

    private function isProtectedResourceMetadataRequest(
        ServerRequestInterface $request,
        ProtectedResourceMetadata $metadata,
    ): bool {
        return $request->getMethod() === 'GET'
            && $request->getUri()->getPath() === $metadata->getMetadataPath()
            && $request->getUri()->getQuery() === (string) parse_url($metadata->getMetadataUrl(), PHP_URL_QUERY);
    }

    private function handleGetRequest(
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
        ?Permissions $permissions = null,
    ): ResponseInterface {
        $protocolVersionResponse = $this->validateProtocolVersion($request, $responseFactory, $streamFactory);
        if ($protocolVersionResponse instanceof ResponseInterface) {
            return $protocolVersionResponse;
        }

        $sessionId = $request->getHeaderLine(self::SESSION_HEADER);
        if ($sessionId === '') {
            return $responseFactory->createResponse(400)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($streamFactory->createStream($this->encodeError(self::SESSION_HEADER . ' header is required.')));
        }

        try {
            $uuid = Uuid::fromString($sessionId);
        } catch (\Throwable) {
            return $responseFactory->createResponse(400)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($streamFactory->createStream($this->encodeError('Invalid ' . self::SESSION_HEADER . ' header.')));
        }

        if (!$this->sessionStore->exists($uuid)) {
            return $this->sessionNotFoundResponse($responseFactory, $streamFactory);
        }

        $session = new \Mcp\Server\Session\Session($this->sessionStore, $uuid);
        $token = $request->getAttribute(AccessToken::class);
        $principal = $request->getAttribute(StreamableHttpTransport::PRINCIPAL_ATTRIBUTE)
            ?? ($token instanceof AccessToken ? $token->getPrincipal() : null);
        // Match SDK Protocol's session binding because GET uses our SSE transport.
        $fingerprint = is_string($principal) && $principal !== '' ? hash('sha256', $principal) : null;
        if ($session->get('_mcp.principal', false) !== $fingerprint) {
            if ($session->isUnreadable()) {
                return $responseFactory->createResponse(503)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($streamFactory->createStream($this->encodeError('Session store is unavailable.')));
            }
            return $this->sessionNotFoundResponse($responseFactory, $streamFactory);
        }
        $scopePolicy = $this->scopePolicy ?? new HttpScopePolicy();
        $requiredScopes = $scopePolicy->methodScopes('GET');
        foreach (array_keys($session->get('resource_subscriptions', [])) as $uri) {
            if (!is_string($uri) || ($permissions !== null && !$permissions->resource($uri))) {
                return $this->permissionDenied($responseFactory, $streamFactory);
            }
            $requiredScopes = array_merge($requiredScopes, $scopePolicy->resourceScopes($uri));
        }
        $scopeResponse = (new HttpScopeMiddleware($scopePolicy, $responseFactory, $streamFactory))
            ->checkScopes($request, array_values(array_unique($requiredScopes)));
        if ($scopeResponse !== null) {
            return $scopeResponse;
        }

        return $this->serverFactory->create(
            $this->sessionStore,
            notificationBus: $this->notificationBus(),
            subscriptionLifetime: $this->sseMaxSeconds,
            requireInit: false,
            permissions: $permissions,
        )->run(
            new StreamableHttpGetTransport(
                sessionIdValue: $uuid,
                responseFactory: $responseFactory,
                maxSeconds: $this->sseMaxSeconds,
                pollIntervalMicros: $this->ssePollIntervalMicros,
            ),
        );
    }

    private function validateProtocolVersion(
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
    ): ?ResponseInterface {
        $response = (new MiddlewareRequestHandler([
            new ProtocolVersionMiddleware(responseFactory: $responseFactory, streamFactory: $streamFactory),
        ], static fn (): ResponseInterface => $responseFactory->createResponse(204)))->handle($request);

        return $response->getStatusCode() === 204 ? null : $response;
    }

    private function sessionIdFromRequest(
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
    ): Uuid|ResponseInterface|null {
        $sessionId = $request->getHeaderLine(self::SESSION_HEADER);
        if ($sessionId === '') {
            return null;
        }

        try {
            return Uuid::fromString($sessionId);
        } catch (\Throwable) {
            return $responseFactory->createResponse(400)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($streamFactory->createStream($this->encodeError('Invalid ' . self::SESSION_HEADER . ' header.')));
        }
    }

    private function sessionNotFoundResponse(
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
    ): ResponseInterface {
        return $responseFactory->createResponse(404)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($streamFactory->createStream($this->encodeError('Session not found or has expired.')));
    }

    private function validateOrigin(
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
    ): ?ResponseInterface {
        if ((new HttpOriginPolicy($this->allowedOrigins))->allows($request->getHeaderLine('Origin'))) {
            return null;
        }

        return $responseFactory->createResponse(403)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($streamFactory->createStream($this->encodeError('Origin is not allowed.')));
    }

    private function rejectQueryCredentials(
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
    ): ?ResponseInterface {
        parse_str($request->getUri()->getQuery(), $query);
        foreach (['access_token', 'token', 'authorization'] as $name) {
            if (array_key_exists($name, $query)) {
                return $responseFactory->createResponse(400)
                    ->withHeader('Content-Type', 'application/json')
                    ->withHeader('WWW-Authenticate', 'Bearer error="invalid_request"')
                    ->withBody($streamFactory->createStream($this->encodeAuthError('invalid_request', 'Query-string credentials are not allowed.')));
            }
        }

        return null;
    }

    private function withStructuredAuthErrorBody(
        ResponseInterface $response,
        StreamFactoryInterface $streamFactory,
    ): ResponseInterface {
        if (!in_array($response->getStatusCode(), [400, 401, 403], true)) {
            return $response;
        }

        if ((string) $response->getBody() !== '') {
            return $response;
        }

        $authenticate = $response->getHeaderLine('WWW-Authenticate');
        $error = str_contains($authenticate, 'insufficient_scope') ? 'insufficient_scope' : 'invalid_token';
        if ($response->getStatusCode() === 400) {
            $error = 'invalid_request';
        } elseif ($response->getStatusCode() === 401 && !str_contains($authenticate, 'error=')) {
            $error = 'authorization_required';
        }

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withBody($streamFactory->createStream($this->encodeAuthError($error, $this->authErrorMessage($error))));
    }

    private function withCorsHeaders(ResponseInterface $response, ServerRequestInterface $request): ResponseInterface
    {
        $origin = trim($request->getHeaderLine('Origin'));
        $headers = [
            'Access-Control-Allow-Origin' => $origin !== '' ? $origin : '*',
            'Access-Control-Allow-Methods' => 'GET, POST, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Accept,Authorization,Content-Type,Last-Event-ID,Mcp-Method,Mcp-Name,Mcp-Protocol-Version,Traceparent,X-Kirby-Upload-Ticket,' . self::SESSION_HEADER,
            'Access-Control-Expose-Headers' => self::SESSION_HEADER . ',Retry-After',
        ];

        foreach ($headers as $name => $value) {
            if (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $value);
            }
        }

        if ($origin !== '') {
            $response = $this->withVaryOrigin($response);
        }

        return $response;
    }

    private function withVaryOrigin(ResponseInterface $response): ResponseInterface
    {
        $vary = $response->getHeaderLine('Vary');
        if ($vary === '') {
            return $response->withHeader('Vary', 'Origin');
        }

        $values = array_map(static fn (string $value): string => strtolower(trim($value)), explode(',', $vary));
        if (!in_array('origin', $values, true)) {
            return $response->withHeader('Vary', $vary . ', Origin');
        }

        return $response;
    }

    private function encodeAuthError(string $error, string $message): string
    {
        return json_encode([
            'jsonrpc' => MessageInterface::JSONRPC_VERSION,
            'error' => [
                'code' => -32001,
                'message' => $message,
                'data' => [
                    'error' => $error,
                ],
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function authErrorMessage(string $error): string
    {
        return match ($error) {
            'authorization_required' => 'Bearer authorization is required.',
            'invalid_request' => 'Malformed authorization request.',
            'insufficient_scope' => 'insufficient_scope',
            default => 'Invalid bearer token.',
        };
    }

    private function encodeError(string $message): string
    {
        return json_encode(Error::forInvalidRequest($message), JSON_THROW_ON_ERROR);
    }

    private function notificationBus(): ?FileNotificationBus
    {
        return is_string($this->projectRoot) ? new FileNotificationBus($this->projectRoot) : null;
    }
}
