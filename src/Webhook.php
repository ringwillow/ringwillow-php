<?php
declare(strict_types=1);

namespace Ringwillow;

final class Webhook
{
    public const EVENTS = [
        'call.completed', 'call.step', 'voicemail.created', 'message.received', 'message.status', 'message.taken', 'lead.created', 'callback.requested',
        'registration.updated', 'registration.approved', 'registration.rejected', 'registration.needs_info',
        'contact.opted_out', 'contact.opted_in', 'call.transcript.ready', 'action.failed', 'order.created', 'order.updated',
        'catalog.synced', 'number.released', 'webhook.endpoint.disabled',
    ];

    /**
     * Checks Ringwillow-Signature ("t=<unix>,v1=<hex>[,v1=<hex>]") against the raw body. Any v1 may match (two are
     * sent while a secret rotates). $tolerance 0 skips the age check.
     */
    public static function verify(string $secret, ?string $header, string $rawBody, int $tolerance = 300): bool
    {
        if ($secret === '' || !$header) {
            return false;
        }
        $t = '';
        $sigs = [];
        foreach (explode(',', $header) as $p) {
            $kv = explode('=', trim($p), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't') {
                $t = $kv[1];
            } elseif ($kv[0] === 'v1') {
                $sigs[] = $kv[1];
            }
        }
        if (!$sigs || !ctype_digit($t)) {
            return false;
        }
        if ($tolerance > 0 && abs(time() - (int) $t) > $tolerance) {
            return false;
        }
        $want = hash_hmac('sha256', $t . '.' . $rawBody, $secret);
        $ok = false;
        foreach ($sigs as $s) {
            $ok = hash_equals($want, $s) || $ok;
        }
        return $ok;
    }

    /** Same scheme for action requests (the action's rws_ secret). */
    public static function verifyAction(string $secret, ?string $header, string $rawBody): bool
    {
        return self::verify($secret, $header, $rawBody);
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
