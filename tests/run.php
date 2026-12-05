<?php
declare(strict_types=1);
spl_autoload_register(fn ($c) => @include __DIR__ . '/../src/' . substr($c, strlen('Ringwillow\\')) . '.php');

use Ringwillow\{Client, RingwillowException, Webhook};

function check(bool $ok, string $what): void { if (!$ok) { fwrite(STDERR, "FAIL: $what\n"); exit(1); } }

$secret = 'whsec_test';
$body = '{"id":"evt_1","type":"call.completed"}';
$header = 't=1700000000,v1=ae8f5284d8343c921cd4611caa0380cdd87c3b5315eb8f564379543765a26705';
check(Webhook::verify($secret, $header, $body, 0), 'valid signature');
check(!Webhook::verify($secret, $header, $body . ' ', 0), 'tampered body');
check(!Webhook::verify('whsec_other', $header, $body, 0), 'wrong secret');
check(!Webhook::verify($secret, $header, $body), 'old timestamp');

$seen = [];
$rw = new Client('rw_live_x', 'https://h/api/v1/', transport: function ($m, $u, $h, $b) use (&$seen) {
    $seen[] = [$m, $u, $h, $b];
    if (count($seen) === 1) return [429, ['retry-after' => '0'], ''];
    if (str_ends_with($u, 'missing')) return [404, [], '{"error":"Not found"}'];
    return [200, [], '{"id":"m1"}'];
});
check($rw->messages->send(['to' => '+15555550123', 'body' => 'hi'])['id'] === 'm1', 'send');
check($seen[1][2]['Authorization'] === 'Bearer rw_live_x', 'auth');
check($seen[1][3] === '{"to":"+15555550123","body":"hi"}', 'body');
$rw->calls->list(['limit' => 5, 'q' => 'oil change']);
check(end($seen)[1] === 'https://h/api/v1/calls?limit=5&q=oil%20change', 'query ' . end($seen)[1]);
try { $rw->calls->get('missing'); check(false, 'no throw'); } catch (RingwillowException $e) { check($e->status === 404 && $e->getMessage() === 'Not found', '404'); }
$seen = [];
$rw = new Client('rw_live_x', 'https://h/api/v1', transport: function ($m, $u, $h, $b) use (&$seen) {
    $seen[] = $h;
    if (count($seen) === 1) return [503, ['retry-after' => '0'], ''];
    if (str_ends_with($u, '/bad')) return [400, [], '{"message":"URL must be https","code":"invalid_field","field":"url","requestId":"req_1"}'];
    return [200, [], '{}'];
});
$rw->messages->send(['to' => '+15555550123', 'body' => 'hi']);
check(!empty($seen[0]['Idempotency-Key']) && $seen[0]['Idempotency-Key'] === $seen[1]['Idempotency-Key'], 'idem reused');
$rw->messages->send(['to' => '+1', 'body' => 'x'], ['idempotency_key' => 'job-42']);
check(end($seen)['Idempotency-Key'] === 'job-42', 'custom key');
$rw->calls->list();
check(!isset(end($seen)['Idempotency-Key']), 'GET no key');
try { $rw->request('POST', '/bad', []); check(false, 'no throw'); } catch (RingwillowException $e) {
    check($e->errorCode === 'invalid_field' && $e->field === 'url' && $e->requestId === 'req_1' && $e->getMessage() === 'URL must be https', 'error fields');
}
check(Webhook::verify($secret, $header . ',v1=00ff', $body, 0), 'rotation 1');
check(Webhook::verify($secret, 't=1700000000,v1=00ff,' . explode(',', $header)[1], $body, 0), 'rotation 2');
echo "ok\n";
