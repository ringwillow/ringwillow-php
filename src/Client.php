<?php
// Ringwillow SDK for PHP. Docs: https://ringwillow.com/docs/sdks
//
//   $rw = new Ringwillow\Client();            // reads RINGWILLOW_KEY
//   $rw->messages->send(['to' => '+15555550123', 'body' => 'Your car is ready.']);
declare(strict_types=1);

namespace Ringwillow;

final class Client
{
    public const VERSION = '1.0.1';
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
            'send' => fn (array $p) => $this->request('POST', '/messages', $p),
        ]);
        $this->webhooks = new Resource([
            'list' => fn () => $this->request('GET', '/webhooks'),
            // Returns ['endpoint' => [...], 'secret' => 'whsec_…']; the secret is shown once.
            'create' => fn (array $p) => $this->request('POST', '/webhooks', $p),
            'delete' => fn (string $wid) => $this->request('DELETE', '/webhooks/' . $id($wid)),
        ]);
        $this->registration = new Resource(['get' => fn () => $this->request('GET', '/registration')]);
        $this->agents = new Resource([
            'list' => fn () => $this->request('GET', '/agents'),
            'get' => fn (string $aid) => $this->request('GET', '/agents/' . $id($aid)),
        ]);
        $this->actions = new Resource(['list' => fn () => $this->request('GET', '/actions')]);
    }

    /** Any endpoint: $rw->request('GET', '/agents'). */
    public function request(string $method, string $path, mixed $body = null, array $query = []): mixed
    {
        $query = array_filter($query, static fn ($v) => $v !== null && $v !== '');
        $url = $this->baseUrl . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        $payload = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $headers = ['Authorization' => 'Bearer ' . $this->key, 'Accept' => 'application/json', 'User-Agent' => 'ringwillow-php/' . self::VERSION];
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        for ($attempt = 0; ; $attempt++) {
            [$status, $resHeaders, $raw] = ($this->transport ?? $this->curl(...))($method, $url, $headers, $payload);
            $ra = isset($resHeaders['retry-after']) && ctype_digit($resHeaders['retry-after']) ? (int) $resHeaders['retry-after'] : null;
            if ($status === 429 && $attempt < $this->maxRetries) {
                sleep(min($ra ?? 1, 30));
                continue;
            }
            $data = $raw === '' ? null : json_decode($raw, true);
            if ($status >= 300) {
                throw new RingwillowException(is_array($data) && isset($data['error']) ? (string) $data['error'] : $raw, $status, $ra);
            }
            return $data;
        }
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
