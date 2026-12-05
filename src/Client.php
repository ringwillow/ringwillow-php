<?php
// Ringwillow SDK for PHP. Docs: https://ringwillow.com/docs/sdks
//
//   $rw = new Ringwillow\Client();            // reads RINGWILLOW_KEY
//   $rw->messages->send(['to' => '+15555550123', 'body' => 'Your car is ready.']);
declare(strict_types=1);

namespace Ringwillow;

final class Client
{
    public const VERSION = '1.1.0';
    public const DEFAULT_BASE_URL = 'https://api.ringwillow.com/api/v1';

    public readonly string $baseUrl;
    public readonly Resource $business;
    public readonly Resource $numbers;
    public readonly Resource $flows;
    public readonly Resource $calls;
    public readonly Resource $messages;
    public readonly Resource $webhooks;
    public readonly Resource $registration;
    public readonly Resource $agents;
    public readonly Resource $actions;
    public readonly Resource $integration;
    private string $key;
    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body): array{int, array, string} */
    private $transport;

    public function __construct(?string $apiKey = null, ?string $baseUrl = null, public int $maxRetries = 2, public int $timeout = 30, ?callable $transport = null)
    {
        $key = $apiKey ?? (getenv('RINGWILLOW_KEY') ?: null);
        if (!$key) {
            throw new \InvalidArgumentException('Ringwillow: pass $apiKey or set RINGWILLOW_KEY');
        }
        $this->key = $key;
        $this->baseUrl = rtrim($baseUrl ?? (getenv('RINGWILLOW_BASE_URL') ?: self::DEFAULT_BASE_URL), '/');
        $this->transport = $transport;
        $id = static fn (string $s): string => rawurlencode($s);
        $this->business = new Resource(['get' => fn () => $this->request('GET', '/business')]);
        $this->numbers = new Resource([
            'list' => fn () => $this->request('GET', '/numbers'),
            'ready' => fn () => $this->request('GET', '/numbers/ready'),
        ]);
        $this->flows = new Resource(['list' => fn () => $this->request('GET', '/flows')]);
        $this->calls = new Resource([
            'list' => fn (array $p = []) => $this->request('GET', '/calls', null, $p),
            'get' => fn (string $cid) => $this->request('GET', '/calls/' . $id($cid)),
            // ['to' => '+1…', 'flowId' => '…', 'from' => '+1…'?] rings a customer and runs a published flow.
            'place' => fn (array $p) => $this->request('POST', '/calls', $p),
        ]);
        $this->messages = new Resource([
            'list' => fn (array $p = []) => $this->request('GET', '/messages', null, $p),
            // Needs approved texting (10DLC) and credit; 409 if the contact replied STOP.
            // Options: ['idempotency_key' => 'order-1042-ready'].
            'send' => fn (array $p, array $o = []) => $this->request('POST', '/messages', $p, [], $o['idempotency_key'] ?? null),
        ]);
        $this->webhooks = new Resource([
            'list' => fn () => $this->request('GET', '/webhooks'),
            // Returns ['endpoint' => [...], 'secret' => 'whsec_…']; the secret is shown once.
            'create' => fn (array $p) => $this->request('POST', '/webhooks', $p),
            // ['url' => …, 'events' => […], 'description' => …, 'active' => true|false]
            'update' => fn (string $wid, array $p) => $this->request('PATCH', '/webhooks/' . $id($wid), $p),
            'delete' => fn (string $wid) => $this->request('DELETE', '/webhooks/' . $id($wid)),
            // Sends one signed test event now and reports the answer.
            'test' => fn (string $wid, string $event = 'ping') => $this->request('POST', '/webhooks/' . $id($wid) . '/test', ['event' => $event]),
            // Delivery log: ['data' => [...], 'nextCursor' => '…']. $p: status, event, before, limit.
            'deliveries' => fn (string $wid, array $p = []) => $this->request('GET', '/webhooks/' . $id($wid) . '/deliveries', null, $p),
            'replay' => fn (string $wid, int $did) => $this->request('POST', '/webhooks/' . $id($wid) . '/deliveries/' . $did . '/replay'),
            'replayFailed' => fn (string $wid, ?string $since = null) => $this->request('POST', '/webhooks/' . $id($wid) . '/replay', $since ? ['since' => $since] : new \stdClass()),
            'rotateSecret' => fn (string $wid, int $graceHours = 24) => $this->request('POST', '/webhooks/' . $id($wid) . '/rotate-secret', ['graceHours' => $graceHours]),
        ]);
        $this->integration = new Resource([
            'health' => fn () => $this->request('GET', '/integration/health'),
            'check' => fn () => $this->request('POST', '/integration/health/check'),
        ]);
        $this->registration = new Resource(['get' => fn () => $this->request('GET', '/registration')]);
        $this->agents = new Resource([
            'list' => fn () => $this->request('GET', '/agents'),
            'get' => fn (string $aid) => $this->request('GET', '/agents/' . $id($aid)),
        ]);
        $this->actions = new Resource(['list' => fn () => $this->request('GET', '/actions')]);
    }

    /**
     * Any endpoint: $rw->request('GET', '/agents'). Writes carry an Idempotency-Key (a new UUID unless you pass one),
     * reused across retries; 429, 5xx and network errors retry with backoff and jitter.
     */
    public function request(string $method, string $path, mixed $body = null, array $query = [], ?string $idempotencyKey = null): mixed
    {
        $method = strtoupper($method);
        $query = array_filter($query, static fn ($v) => $v !== null && $v !== '');
        $url = $this->baseUrl . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        $payload = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $headers = ['Authorization' => 'Bearer ' . $this->key, 'Accept' => 'application/json', 'User-Agent' => 'ringwillow-php/' . self::VERSION];
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            $headers['Idempotency-Key'] = $idempotencyKey ?? self::uuid();
        }
        for ($attempt = 0; ; $attempt++) {
            try {
                [$status, $resHeaders, $raw] = ($this->transport ?? $this->curl(...))($method, $url, $headers, $payload);
            } catch (RingwillowException $e) {
                if ($e->status === 0 && $attempt < $this->maxRetries) {
                    usleep(self::backoffMicros($attempt));
                    continue;
                }
                throw $e;
            }
            $ra = isset($resHeaders['retry-after']) && ctype_digit($resHeaders['retry-after']) ? (int) $resHeaders['retry-after'] : null;
            if (($status === 429 || $status >= 500 || ($status === 409 && $ra !== null)) && $attempt < $this->maxRetries) {
                $ra !== null ? sleep(min($ra, 30)) : usleep(self::backoffMicros($attempt));
                continue;
            }
            $data = $raw === '' ? null : json_decode($raw, true);
            if ($status >= 300) {
                $d = is_array($data) ? $data : [];
                throw new RingwillowException(
                    (string) ($d['message'] ?? $d['error'] ?? $raw),
                    $status,
                    $ra,
                    (string) ($d['code'] ?? ''),
                    isset($d['field']) ? (string) $d['field'] : null,
                    isset($d['requestId']) ? (string) $d['requestId'] : ($resHeaders['x-request-id'] ?? null),
                );
            }
            return $data;
        }
    }

    /** 0.5 s, 1 s, 2 s … capped at 8 s, times 0.5–1 (jitter). */
    private static function backoffMicros(int $attempt): int
    {
        return (int) (min(500000 * (2 ** $attempt), 8000000) * (0.5 + mt_rand() / mt_getrandmax() / 2));
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** @return array{int, array<string,string>, string} */
    private function curl(string $method, string $url, array $headers, ?string $body): array
    {
        $h = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => array_map(static fn ($k, $v) => "$k: $v", array_keys($headers), $headers),
            CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$h) {
                $p = explode(':', $line, 2);
                if (count($p) === 2) {
                    $h[strtolower(trim($p[0]))] = trim($p[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RingwillowException('Network error: ' . $err, 0);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, $h, (string) $raw];
    }
}
