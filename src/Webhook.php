<?php
declare(strict_types=1);

namespace Ringwillow;

final class Webhook
{
    public const EVENTS = [
        'call.completed', 'call.step', 'voicemail.created', 'message.received', 'message.status', 'message.taken', 'lead.created', 'callback.requested',
        'registration.updated', 'registration.approved', 'registration.rejected', 'registration.needs_info',
        'contact.opted_out', 'contact.opted_in',
    ];

    /** Checks Ringwillow-Signature ("t=<unix>,v1=<hex>") against the raw body. $tolerance 0 skips the age check. */
    public static function verify(string $secret, ?string $header, string $rawBody, int $tolerance = 300): bool
    {
        if ($secret === '' || !$header) {
            return false;
        }
        $parts = [];
        foreach (explode(',', $header) as $p) {
            $kv = explode('=', trim($p), 2);
            if (count($kv) === 2) {
                $parts[$kv[0]] = $kv[1];
            }
        }
        if (!isset($parts['t'], $parts['v1']) || !ctype_digit($parts['t'])) {
            return false;
        }
        if ($tolerance > 0 && abs(time() - (int) $parts['t']) > $tolerance) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $parts['t'] . '.' . $rawBody, $secret), $parts['v1']);
    }

    /** Verifies, then decodes a delivery. Throws RingwillowException (400) if the signature is wrong. */
    public static function parse(string $secret, ?string $header, string $rawBody, int $tolerance = 300): array
    {
        if (!self::verify($secret, $header, $rawBody, $tolerance)) {
            throw new RingwillowException('Bad Ringwillow-Signature', 400);
        }
        return json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
    }
}
