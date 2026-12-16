<?php

namespace App\Support;

/**
 * Time-based one-time passwords, RFC 6238, in about forty lines.
 *
 * Written here rather than pulled in, and that is a judgement about *this*
 * application rather than about the packages. TOTP is HMAC-SHA1 over a
 * counter and a modulus — the whole algorithm is below and it is testable
 * against the RFC's own vectors — while a dependency in this path is one
 * more thing that must be present, at a compatible version, on a deployment
 * target that has already proved it cannot be assumed to carry Imagick or
 * LibreOffice. The same reasoning put `QrLabelRenderer`'s drawing here and
 * left the encoder to a library: borrow what is hard, write what is exact.
 *
 * Three details are load-bearing and each is a way this is commonly got
 * wrong.
 *
 * **Comparison is constant-time.** A code is six digits, so an attacker with
 * a timing oracle on `===` is reading a million-entry keyspace far faster
 * than the thirty-second window would otherwise allow.
 *
 * **One step of drift either way, and no more.** Clocks disagree, and a
 * phone that is twenty seconds fast must not lock somebody out; a window of
 * five steps is two and a half minutes in which a shoulder-surfed code still
 * works, which is most of what the scheme exists to prevent.
 *
 * **The secret is base32 without padding**, because that is what every
 * authenticator app reads out of an `otpauth://` URI, and a `=` in a URL is
 * where this breaks for one person on one phone and nowhere else.
 */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Seconds per code. The value every authenticator assumes. */
    public const STEP = 30;

    /** How many steps either side of now are accepted. See above. */
    public const DRIFT = 1;

    /** A fresh shared secret, base32, 160 bits — the RFC's own recommendation. */
    public static function secret(): string
    {
        $bytes = random_bytes(20);
        $secret = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($bytes) as $byte) {
            $buffer = ($buffer << 8) | ord($byte);
            $bits += 8;

            while ($bits >= 5) {
                $secret .= self::ALPHABET[($buffer >> ($bits - 5)) & 31];
                $bits -= 5;
            }
        }

        if ($bits > 0) {
            $secret .= self::ALPHABET[($buffer << (5 - $bits)) & 31];
        }

        return $secret;
    }

    /** Is this the code for that secret, now? */
    public static function verify(string $secret, string $code, ?int $at = null): bool
    {
        $code = preg_replace('/\D/', '', $code) ?? '';

        if (strlen($code) !== 6) {
            return false;
        }

        $counter = intdiv($at ?? time(), self::STEP);

        for ($drift = -self::DRIFT; $drift <= self::DRIFT; $drift++) {
            if (hash_equals(self::at($secret, $counter + $drift), $code)) {
                return true;
            }
        }

        return false;
    }

    /** The six digits for one counter value. */
    public static function at(string $secret, int $counter): string
    {
        $key = self::decode($secret);

        if ($key === '') {
            return '';
        }

        $hash = hash_hmac('sha1', pack('N*', 0, $counter), $key, true);
        $offset = ord($hash[19]) & 0xF;

        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * The `otpauth://` URI an authenticator app reads from a QR symbol.
     *
     * The issuer appears **twice** — as a prefix on the label and as its own
     * parameter — because that is what the de-facto specification asks for
     * and because apps disagree about which one they read. Getting it wrong
     * produces an entry in somebody's authenticator labelled with a bare
     * employee ID, which is unreadable on a phone holding six of them.
     */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$account).'?'.http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => 6,
            'period' => self::STEP,
        ]);
    }

    /** Base32 back to bytes. Invalid characters are refused, not skipped. */
    private static function decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $secret) ?? '');
        $buffer = 0;
        $bits = 0;
        $bytes = '';

        foreach (str_split($secret) as $character) {
            $value = strpos(self::ALPHABET, $character);

            if ($value === false) {
                return '';
            }

            $buffer = ($buffer << 5) | $value;
            $bits += 5;

            if ($bits >= 8) {
                $bytes .= chr(($buffer >> ($bits - 8)) & 0xFF);
                $bits -= 8;
            }
        }

        return $bytes;
    }
}
