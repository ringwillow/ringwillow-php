# Ringwillow SDK for PHP

Official SDK for [Ringwillow](https://ringwillow.com): phone numbers, call flows, AI voice, texting (A2P 10DLC) and signed webhooks. PHP 8.1+ with curl.

## Install

```sh
composer config repositories.ringwillow composer https://ringwillow.com/composer
composer require ringwillow/ringwillow
```

## Use

Create a project key (`rw_live_…`) in the console under API & MCP and put it in `RINGWILLOW_KEY`. Never commit it.

```php
$rw = new Ringwillow\Client(); // reads RINGWILLOW_KEY
$calls = $rw->calls->list(['limit' => 20]);
$rw->messages->send(['to' => '+15555550123', 'body' => 'Your car is ready.']);

// Webhook route (raw body!)
$ok = Ringwillow\Webhook::verify(getenv('RINGWILLOW_WEBHOOK_SECRET'), $_SERVER['HTTP_RINGWILLOW_SIGNATURE'] ?? null, file_get_contents('php://input'));
```

Every group: `business`, `numbers` (list, ready), `flows`, `calls` (list, get, place), `messages` (list, send), `webhooks` (list, create, delete), `registration`. Anything else: the generic request method with a path from the [API reference](https://ringwillow.com/docs/api).

- Errors carry the HTTP status and the API's message. A 429 is retried after `Retry-After` (2 tries).
- A 402 means the account needs credit; a 409 on send means the contact replied STOP.
- Texts need approved 10DLC texting. Calls-only projects can still read calls and place calls.

Docs: https://ringwillow.com/docs/sdks · For AI assistants: https://ringwillow.com/llms.txt

© O2A2 LLC. MIT licence.
