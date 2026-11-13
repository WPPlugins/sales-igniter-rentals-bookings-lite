<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Server;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Confirm\PreviewTokens;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Error\ErrorCode;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Error\ToolError;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Http\Request;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Http\Response;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Package;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Port\AuditEntry;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Port\AuditLog;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Port\RateLimiter;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Port\Reporter;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Port\WriteTool;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Schema\Validator;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Spec\Catalog;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Spec\ToolSpec;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Support\Json;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Preview;

/**
 * A stateless MCP server over Streamable HTTP (one POST = one JSON-RPC message, one JSON reply).
 *
 * Modern clients (2026-07-28) send their version, identity and capabilities in `params._meta` and mirror the
 * method and tool name in headers; legacy clients (2025-03-26 .. 2025-11-25) open with `initialize`, and are then
 * served without a session. Supported methods: server/discover, initialize, ping, tools/list, tools/call.
 * In-process callers (our chat) use callTool() directly, without HTTP.
 */
final class Server
{
    private const META_VERSION = 'io.modelcontextprotocol/protocolVersion';
    private const META_CLIENT = 'io.modelcontextprotocol/clientInfo';
    private const CONFIRM_TOOL = 'confirm_change';

    public function __construct(
        private readonly ServerConfig $config,
        private readonly Catalog $catalog,
        private readonly ToolRegistry $registry,
        private readonly ?RateLimiter $rateLimiter = null,
        private readonly ?AuditLog $audit = null,
        private readonly ?Reporter $reporter = null,
        private readonly ?PreviewTokens $tokens = null,
        private readonly ?\Closure $now = null,
    ) {
    }

    public function handle(Request $request, CallContext $context): Response
    {
        if (strtoupper($request->method) !== 'POST') {
            return new Response(405, ['Allow' => 'POST'], '');
        }
        $origin = $request->header('origin');
        if ($origin !== null && $this->config->allowedOrigins !== null
            && !in_array(rtrim($origin, '/'), $this->config->allowedOrigins, true)) {
            return $this->errorResponse(403, null, new ProtocolError(ProtocolError::INVALID_REQUEST, 'Origin not allowed'));
        }
        try {
            $message = Json::decode($request->body);
        } catch (\JsonException) {
            return $this->errorResponse(400, null, new ProtocolError(ProtocolError::PARSE_ERROR, 'Parse error'));
        }
        if (!is_array($message) || array_is_list($message) || ($message['jsonrpc'] ?? null) !== '2.0'
            || !is_string($message['method'] ?? null)) {
            return $this->errorResponse(400, null, new ProtocolError(ProtocolError::INVALID_REQUEST, 'Invalid Request: one JSON-RPC 2.0 request per POST'));
        }
        $method = $message['method'];
        if (!array_key_exists('id', $message)) {
            return new Response(202, [], ''); // a notification (e.g. notifications/initialized): accepted, nothing to say
        }
        $id = $message['id'];
        if (!is_string($id) && !is_int($id)) {
            return $this->errorResponse(400, null, new ProtocolError(ProtocolError::INVALID_REQUEST, 'Invalid Request: id must be a string or a number'));
        }
        $params = $message['params'] ?? [];
        if (!is_array($params) || ($params !== [] && array_is_list($params))) {
            return $this->errorResponse(400, $id, new ProtocolError(ProtocolError::INVALID_PARAMS, 'Invalid params'));
        }
        /** @var array<string, mixed> $params */
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $modern = $method !== 'initialize' && isset($meta[self::META_VERSION]);

        try {
            if ($modern) {
                $version = $this->checkModern($request, $method, $params, $meta);
                $client = is_array($meta[self::META_CLIENT] ?? null) ? $meta[self::META_CLIENT] : [];
            } else {
                $version = $this->checkLegacy($request, $method, $params);
                $client = is_array($params['clientInfo'] ?? null) ? $params['clientInfo'] : [];
            }
            $reported = is_string($client['name'] ?? null) ? substr($client['name'], 0, 100) : null;
            // the staff door names the client after the credential; what the AI app says it is stays its own words
            $fixed = $context->audience === ToolSpec::AUDIENCE_STAFF && $context->clientName !== null;
            $context = $context->withClient(
                $fixed ? $context->clientName : ($reported ?? $context->clientName),
                is_string($client['version'] ?? null) ? substr($client['version'], 0, 50) : $context->clientVersion,
                $version,
                $fixed && $reported !== null ? ['reported_client' => $reported] : [],
            );
            $result = $this->dispatch($method, $params, $context, $modern);
        } catch (ProtocolError $e) {
            return $this->errorResponse($this->statusFor($e, $modern), $id, $e);
        }
        return $this->json(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    /**
     * Runs one tool for an in-process caller (no HTTP, no headers). Throws ProtocolError for an unknown tool;
     * every other refusal comes back as an error ToolResult.
     *
     * @param array<string, mixed> $arguments
     */
    public function callTool(string $name, array $arguments, CallContext $context): ToolResult
    {
        $spec = $this->visibleTool($name, $context);
        if ($spec === null) {
            throw new ProtocolError(ProtocolError::INVALID_PARAMS, 'Unknown tool: ' . $name);
        }
        $outcome = 'ok';
        try {
            foreach ($spec->scopes as $scope) {
                if (!$context->hasScope($scope)) {
                    throw new ToolError(ErrorCode::InsufficientScope, 'This connection lacks the scope ' . $scope . '.', ['scope' => $scope]);
                }
            }
            $this->rateLimit($spec, $context);
            $arguments = Validator::applyDefaults($arguments, $spec->inputSchema);
            /** @var array<string, mixed> $arguments */
            $violations = Validator::validate($arguments, $spec->inputSchema, 'arguments');
            if ($violations !== []) {
                throw new ToolError(ErrorCode::InvalidInput, 'The arguments are not valid: ' . implode('; ', array_slice($violations, 0, 5)),
                    ['violations' => array_slice($violations, 0, 10)]);
            }
            $structured = $this->run($spec, $arguments, $context);
            if ($this->config->validateOutput) {
                $problems = Validator::validate($structured, $spec->outputSchema, 'result');
                if ($problems !== []) {
                    throw new \UnexpectedValueException('Tool ' . $spec->name . ' broke its output schema: ' . implode('; ', array_slice($problems, 0, 5)));
                }
            }
            $result = ToolResult::ok($structured);
            if (($structured['applied'] ?? null) === false && isset($structured['confirm_token'])) {
                $outcome = 'previewed';
            }
        } catch (ToolError $e) {
            $outcome = $e->errorCode->value;
            $result = ToolResult::fromError($e);
        } catch (ProtocolError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->reporter?->report($e, $name);
            $this->record($spec, $arguments, $context, 'internal_error');
            throw new ProtocolError(ProtocolError::INTERNAL_ERROR, 'Internal error');
        }
        $this->record($spec, $arguments, $context, $outcome);
        return $result;
    }

    /**
     * The tools this caller may see, in name order.
     *
     * @return list<ToolSpec>
     */
    public function tools(CallContext $context): array
    {
        $out = [];
        foreach ($this->catalog->all() as $spec) {
            if ($this->visibleTool($spec->name, $context) !== null) {
                $out[] = $spec;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<array-key, mixed> $meta
     */
    private function checkModern(Request $request, string $method, array $params, array $meta): string
    {
        $version = $meta[self::META_VERSION];
        if (!is_string($version)) {
            throw new ProtocolError(ProtocolError::INVALID_PARAMS, 'Invalid params: _meta protocolVersion must be a string');
        }
        $header = $request->header('mcp-protocol-version');
        if ($header === null) {
            throw new ProtocolError(ProtocolError::HEADER_MISMATCH, 'Header mismatch: MCP-Protocol-Version header is missing');
        }
        if ($header !== $version) {
            throw new ProtocolError(ProtocolError::HEADER_MISMATCH, 'Header mismatch: MCP-Protocol-Version header does not match _meta');
        }
        if (!in_array($version, Package::MODERN_VERSIONS, true)) {
            throw new ProtocolError(ProtocolError::UNSUPPORTED_VERSION, 'Unsupported protocol version',
                ['supported' => Package::supportedVersions(), 'requested' => $version]);
        }
        $methodHeader = $request->header('mcp-method');
        if ($methodHeader === null || $methodHeader !== $method) {
            throw new ProtocolError(ProtocolError::HEADER_MISMATCH, 'Header mismatch: Mcp-Method header '
                . ($methodHeader === null ? 'is missing' : 'does not match the body'));
        }
        if ($method === 'tools/call') {
            $nameHeader = $request->header('mcp-name');
            $name = $params['name'] ?? null;
            if ($nameHeader === null || !is_string($name) || self::decodeHeader($nameHeader) !== $name) {
                throw new ProtocolError(ProtocolError::HEADER_MISMATCH, 'Header mismatch: Mcp-Name header '
                    . ($nameHeader === null ? 'is missing' : 'does not match params.name'));
            }
        }
        return $version;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function checkLegacy(Request $request, string $method, array $params): string
    {
        if ($method === 'initialize') {
            $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
            return in_array($requested, Package::LEGACY_VERSIONS, true) ? $requested : Package::LEGACY_VERSIONS[0];
        }
        $header = $request->header('mcp-protocol-version');
        if ($header === null) {
            return '2025-03-26'; // clients before 2025-06-18 did not send the header
        }
        if (in_array($header, Package::MODERN_VERSIONS, true)) {
            throw new ProtocolError(ProtocolError::HEADER_MISMATCH, 'Header mismatch: a ' . $header . ' request needs _meta.' . self::META_VERSION);
        }
        if (!in_array($header, Package::LEGACY_VERSIONS, true)) {
            throw new ProtocolError(ProtocolError::UNSUPPORTED_VERSION, 'Unsupported protocol version',
                ['supported' => Package::supportedVersions(), 'requested' => $header]);
        }
        return $header;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|\stdClass
     */
    private function dispatch(string $method, array $params, CallContext $context, bool $modern): array|\stdClass
    {
        switch ($method) {
            case 'initialize':
                return [
                    'protocolVersion' => (string) $context->protocolVersion,
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => $this->serverInfo(),
                    'instructions' => (string) $this->config->instructions,
                ];
            case 'server/discover':
                return [
                    'resultType' => 'complete',
                    'supportedVersions' => Package::supportedVersions(),
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    '_meta' => ['io.modelcontextprotocol/serverInfo' => $this->serverInfo()],
                    'instructions' => (string) $this->config->instructions,
                    'ttlMs' => $this->config->listTtlMs,
                    'cacheScope' => $this->config->cacheScope,
                ];
            case 'ping':
                return $modern ? ['resultType' => 'complete'] : new \stdClass();
            case 'tools/list':
                $tools = array_map(static fn (ToolSpec $t): array => $t->toMcp(), $this->tools($context));
                return $modern
                    ? ['resultType' => 'complete', 'tools' => $tools, 'ttlMs' => $this->config->listTtlMs, 'cacheScope' => $this->config->cacheScope]
                    : ['tools' => $tools];
            case 'tools/call':
                $name = $params['name'] ?? null;
                if (!is_string($name) || $name === '') {
                    throw new ProtocolError(ProtocolError::INVALID_PARAMS, 'Invalid params: name is required');
                }
                $arguments = $params['arguments'] ?? [];
                if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
                    throw new ProtocolError(ProtocolError::INVALID_PARAMS, 'Invalid params: arguments must be an object');
                }
                /** @var array<string, mixed> $arguments */
                return $this->callTool($name, $arguments, $context)->toMcp($modern);
            default:
                throw new ProtocolError(ProtocolError::METHOD_NOT_FOUND, 'Method not found: ' . $method);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function run(ToolSpec $spec, array $arguments, CallContext $context): array
    {
        if ($spec->name === self::CONFIRM_TOOL) {
            return $this->confirm($arguments, $context);
        }
        $handler = $this->registry->get($spec->name);
        if ($handler instanceof WriteTool) {
            if ($this->tokens === null || $context->principal === null) {
                throw new ToolError(ErrorCode::Forbidden, 'Changes need a signed-in staff connection.');
            }
            $preview = $handler->preview($arguments, $context);
            $issued = $this->tokens->issue($context->principal, $spec->name, $arguments, $preview->fingerprint);
            return [
                'preview' => self::normalize($preview),
                'confirm_token' => $issued['token'],
                'expires_at' => $issued['expires_at'],
                'applied' => false,
            ];
        }
        if ($handler === null) {
            throw new ProtocolError(ProtocolError::INVALID_PARAMS, 'Unknown tool: ' . $spec->name);
        }
        return self::normalize($handler($arguments, $context));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function confirm(array $arguments, CallContext $context): array
    {
        if ($this->tokens === null || $context->principal === null) {
            throw new ToolError(ErrorCode::Forbidden, 'Changes need a signed-in staff connection.');
        }
        $token = is_string($arguments['confirm_token'] ?? null) ? $arguments['confirm_token'] : '';
        $payload = $this->tokens->redeem($token, $context->principal);
        $handler = $this->registry->get($payload->tool);
        $spec = $this->visibleTool($payload->tool, $context);
        if (!$handler instanceof WriteTool || $spec === null) {
            throw new ToolError(ErrorCode::ConfirmationRequired, 'The previewed tool is not available here.');
        }
        foreach ($spec->scopes as $scope) {
            if (!$context->hasScope($scope)) {
                throw new ToolError(ErrorCode::InsufficientScope, 'This connection lacks the scope ' . $scope . '.', ['scope' => $scope]);
            }
        }
        try {
            $this->limitChange($payload->tool, $context);
        } catch (ToolError $e) {
            $this->record($spec, $payload->arguments, $context, 'apply_' . $e->errorCode->value);
            throw $e;
        }
        try {
            $result = self::normalize($handler->apply($payload->arguments, $context, $payload->fingerprint));
        } catch (ToolError $e) {
            $this->record($spec, $payload->arguments, $context, 'apply_' . $e->errorCode->value);
            throw $e;
        }
        if ($this->config->validateOutput && $spec->resultSchema !== null) {
            $problems = Validator::validate($result, $spec->resultSchema, 'result');
            if ($problems !== []) {
                // The change is made: say so (a retry must not apply it twice), report the broken result, show no data.
                $this->reporter?->report(new \UnexpectedValueException('Tool ' . $spec->name . ' applied, but broke its result schema: '
                    . implode('; ', array_slice($problems, 0, 5))), $spec->name);
                $result = ['done' => true, 'note' => 'Applied. The details could not be shown; look the change up again.'];
            }
        }
        $this->record($spec, $payload->arguments, $context, 'applied');
        return ['applied' => true, 'tool' => $payload->tool, 'result' => $result === [] ? ['done' => true] : $result];
    }

    private function visibleTool(string $name, CallContext $context): ?ToolSpec
    {
        $spec = $this->catalog->get($name);
        if ($spec === null || !in_array($spec->audience, $this->config->audiences, true)) {
            return null;
        }
        if ($spec->audience === ToolSpec::AUDIENCE_STAFF && $context->audience !== ToolSpec::AUDIENCE_STAFF) {
            return null;
        }
        if ($name === self::CONFIRM_TOOL) {
            return $this->tokens !== null && $this->hasWriteTools() ? $spec : null;
        }
        return $this->registry->has($name) ? $spec : null;
    }

    private function hasWriteTools(): bool
    {
        foreach ($this->registry->names() as $name) {
            if ($this->registry->get($name) instanceof WriteTool) {
                return true;
            }
        }
        return false;
    }

    private function rateLimit(ToolSpec $spec, CallContext $context): void
    {
        if ($this->rateLimiter === null) {
            return;
        }
        foreach ($this->config->rateLimits as $rule) {
            if ($rule->changes !== null) {
                continue;
            }
            $who = self::rateSubject($rule, $context);
            if ($who === null) {
                continue;
            }
            $key = $this->config->name . ':' . $rule->scope . ':' . $rule->windowSeconds . ':' . hash('sha256', $who);
            $wait = $this->rateLimiter->attempt($key, $rule->limit, $rule->windowSeconds, $spec->rateCost);
            if ($wait !== null) {
                throw new ToolError(ErrorCode::RateLimited, 'Too many calls; try again in ' . max(1, $wait) . ' seconds.', [], max(1, $wait));
            }
        }
    }

    /** The change rules, when confirm_change is about to apply a change of `$tool`. */
    private function limitChange(string $tool, CallContext $context): void
    {
        if ($this->rateLimiter === null) {
            return;
        }
        foreach ($this->config->rateLimits as $rule) {
            if (!$rule->countsChange($tool)) {
                continue;
            }
            $who = self::rateSubject($rule, $context);
            if ($who === null) {
                continue;
            }
            $key = $this->config->name . ':changes:' . hash('sha256', implode(',', (array) $rule->changes)) . ':' . $rule->scope . ':'
                . $rule->windowSeconds . ':' . hash('sha256', $who);
            $wait = $this->rateLimiter->attempt($key, $rule->limit, $rule->windowSeconds, 1);
            if ($wait !== null) {
                $minutes = (int) ceil(max(1, $wait) / 60);
                throw new ToolError(ErrorCode::RateLimited, 'Too many changes for now; nothing was changed. Try again in about '
                    . $minutes . ($minutes === 1 ? ' minute' : ' minutes') . ', then preview the change again.', [], max(1, $wait));
            }
        }
    }

    private static function rateSubject(RateLimitRule $rule, CallContext $context): ?string
    {
        $who = match ($rule->scope) {
            RateLimitRule::PER_IP => $context->ip,
            RateLimitRule::PER_PRINCIPAL => $context->principal ?? $context->ip,
            RateLimitRule::PER_PERSON => $context->person ?? $context->principal ?? $context->ip,
            default => 'all',
        };
        return $who === null || $who === '' ? null : $who;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function record(ToolSpec $spec, array $arguments, CallContext $context, string $outcome): void
    {
        if ($this->audit === null || ($context->audience !== ToolSpec::AUDIENCE_STAFF && !$spec->write)) {
            return;
        }
        $summary = [];
        foreach ($arguments as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $summary[$key] = is_string($value) ? substr($value, 0, 64) : $value;
            } else {
                $summary[$key] = '[' . gettype($value) . ']';
            }
        }
        unset($summary['confirm_token']);
        $now = $this->now !== null ? ($this->now)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->audit->record(new AuditEntry(
            $now instanceof \DateTimeImmutable ? $now : new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            $context->principal,
            $context->clientName,
            $spec->name,
            $summary,
            $outcome,
            $context->audience,
            is_string($context->attribute('reported_client')) ? (string) $context->attribute('reported_client') : null,
        ));
    }

    /** @return array{name: string, version: string, title?: string} */
    private function serverInfo(): array
    {
        $info = ['name' => $this->config->name, 'version' => $this->config->version];
        if ($this->config->title !== null) {
            $info['title'] = $this->config->title;
        }
        return $info;
    }

    /**
     * Turns a handler's answer (value objects, JsonSerializable, arrays) into plain arrays.
     *
     * @return array<string, mixed>
     */
    public static function normalize(mixed $value): array
    {
        $out = self::plain($value);
        if (!is_array($out)) {
            throw new \UnexpectedValueException('A tool must return an object.');
        }
        /** @var array<string, mixed> $out */
        return $out;
    }

    private static function plain(mixed $value): mixed
    {
        if ($value instanceof \JsonSerializable) {
            return self::plain($value->jsonSerialize());
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = self::plain($v);
            }
            return $value;
        }
        if (is_object($value)) {
            throw new \UnexpectedValueException('Unsupported value of class ' . $value::class . ' in a tool result.');
        }
        return $value;
    }

    private static function decodeHeader(string $value): string
    {
        if (str_starts_with($value, '=?base64?') && str_ends_with($value, '?=')) {
            $decoded = base64_decode(substr($value, 9, -2), true);
            return $decoded === false ? "\0invalid" : $decoded;
        }
        return $value;
    }

    private function statusFor(ProtocolError $e, bool $modern): int
    {
        $code = $e->getCode();
        if ($code === ProtocolError::PARSE_ERROR || $code === ProtocolError::INVALID_REQUEST
            || $code === ProtocolError::HEADER_MISMATCH || $code === ProtocolError::UNSUPPORTED_VERSION) {
            return 400;
        }
        if (!$modern) {
            return $code === ProtocolError::INTERNAL_ERROR ? 500 : 200;
        }
        return match ($code) {
            ProtocolError::METHOD_NOT_FOUND => 404,
            ProtocolError::INTERNAL_ERROR => 500,
            default => 200,
        };
    }

    private function errorResponse(int $status, string|int|null $id, ProtocolError $e): Response
    {
        $error = ['code' => $e->getCode(), 'message' => $e->getMessage()];
        if ($e->data !== null) {
            $error['data'] = $e->data;
        }
        $payload = ['jsonrpc' => '2.0'];
        if ($id !== null) {
            $payload['id'] = $id;
        }
        $payload['error'] = $error;
        return $this->json($status, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(int $status, array $payload): Response
    {
        return new Response($status, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], Json::encode($payload));
    }
}
