<?php

namespace App\Services\MediaEnhance;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** One authenticated, streamable HTTP MCP session per worker invocation. */
class HiggsfieldMcp
{
    private const ENDPOINT = 'https://mcp.higgsfield.ai/mcp';
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    private int $sequence = 0;
    private ?string $session = null;
    private ?string $version = null;
    private ?array $tools = null;

    public function __construct(private HiggsfieldConnection $connection, private ?string $candidateToken = null) {}

    public function usingToken(string $token): self
    {
        return new self($this->connection, $token);
    }

    public function supports(string $name): bool
    {
        if ($this->tools === null) {
            $tools = [];
            $cursor = null;
            $seen = [];
            do {
                $page = $this->rpc('tools/list', $cursor ? ['cursor' => $cursor] : []);
                foreach ($page['tools'] ?? [] as $tool) {
                    if (is_string($tool['name'] ?? null)) $tools[$tool['name']] = true;
                }
                $cursor = $page['nextCursor'] ?? null;
                if ($cursor && (! is_string($cursor) || isset($seen[$cursor]))) {
                    throw new RuntimeException('Higgsfield tool discovery returned an invalid cursor.');
                }
                if ($cursor) $seen[$cursor] = true;
            } while ($cursor);
            $this->tools = $tools;
        }
        return isset($this->tools[$name]);
    }

    public function call(string $name, array $arguments): array
    {
        if (! $this->supports($name)) throw new RuntimeException('Higgsfield does not expose the required tool.');
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        if (! empty($result['isError'])) throw new RuntimeException('The Higgsfield tool returned an error.');
        $data = $result['structuredContent'] ?? null;
        if (! is_array($data)) {
            foreach ($result['content'] ?? [] as $block) {
                if (($block['type'] ?? null) !== 'text') continue;
                $data = json_decode($block['text'] ?? '', true);
                if (is_array($data)) break;
            }
        }
        if (! is_array($data) || ! empty($data['error'])) throw new RuntimeException('Invalid Higgsfield tool result.');
        return $data;
    }

    private function rpc(string $method, array $parameters): array
    {
        if ($this->version === null) {
            $init = $this->request('initialize', ['protocolVersion' => self::VERSIONS[0], 'capabilities' => (object) [],
                'clientInfo' => ['name' => 'ReProDashboard', 'version' => '1.0']]);
            $version = $init['protocolVersion'] ?? null;
            if (! in_array($version, self::VERSIONS, true)) throw new RuntimeException('Unsupported Higgsfield MCP protocol.');
            $this->version = $version;
            $this->request('notifications/initialized', [], true);
        }
        return $this->request($method, $parameters);
    }

    private function request(string $method, array $parameters, bool $notify = false): array
    {
        $payload = ['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $parameters];
        if (! $notify) $payload['id'] = ++$this->sequence;
        $headers = array_filter(['Mcp-Session-Id' => $this->session, 'MCP-Protocol-Version' => $this->version]);
        $send = fn (string $token) => Http::withToken($token)->withHeaders($headers)
            ->accept('application/json, text/event-stream')->connectTimeout(8)->timeout(60)
            ->withoutRedirecting()->post(self::ENDPOINT, $payload);
        $token = $this->candidateToken ?? $this->connection->accessToken();
        $response = $send($token);
        // Only an explicit 401 proves the request was rejected before execution.
        if ($response->unauthorized() && $this->candidateToken === null) $response = $send($this->connection->accessToken($token));
        if (! $response->successful()) throw new RuntimeException('Higgsfield MCP request failed (HTTP '.$response->status().').');
        if ($method === 'initialize') $this->session = $response->header('Mcp-Session-Id') ?: null;
        if ($notify) return [];
        $envelopes = [];
        if (str_starts_with(strtolower($response->header('Content-Type') ?? ''), 'text/event-stream')) {
            foreach (preg_split('/\r?\n\r?\n/', $response->body()) as $event) {
                preg_match_all('/^data: ?(.*)$/m', $event, $data);
                if ($data[1]) $envelopes[] = json_decode(implode("\n", $data[1]), true);
            }
        } else {
            $envelopes[] = $response->json();
        }
        foreach ($envelopes as $message) {
            if (($message['id'] ?? null) === $payload['id'] && is_array($message['result'] ?? null)) return $message['result'];
        }
        throw new RuntimeException('Higgsfield did not acknowledge the request.');
    }
}

