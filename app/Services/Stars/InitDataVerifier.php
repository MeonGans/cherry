<?php

namespace App\Services\Stars;

final class InitDataVerifier
{
    public function verify(mixed $raw): array
    {
        $token = config('stars.token');
        abort_unless(is_string($token) && $token !== '', 503);
        abort_unless(is_string($raw) && $raw !== '' && strlen($raw) <= 16384 && ! preg_match('/%(?![a-f0-9]{2})/i', $raw), 401);
        $fields = [];
        foreach (explode('&', $raw) as $pair) {
            abort_unless(str_contains($pair, '='), 401);
            [$key, $value] = array_map('urldecode', explode('=', $pair, 2));
            abort_if(! preg_match('/\A[a-zA-Z0-9_]+\z/', $key) || isset($fields[$key]) || strpbrk($value, "\r\n") !== false, 401);
            $fields[$key] = $value;
        }
        $hash = $fields['hash'] ?? '';
        unset($fields['hash']);
        ksort($fields, SORT_STRING);
        $lines = [];
        foreach ($fields as $key => $value) {
            $lines[] = "$key=$value";
        }
        $secret = hash_hmac('sha256', $token, 'WebAppData', true);
        abort_unless(preg_match('/\A[0-9a-f]{64}\z/', $hash)
            && hash_equals(hash_hmac('sha256', implode("\n", $lines), $secret), $hash), 401);
        $id = json_decode($fields['user'] ?? '', true)['id'] ?? null;
        $date = $fields['auth_date'] ?? '';
        abort_unless(is_int($id) && $id > 0 && ctype_digit($date), 401);
        $age = StarsClock::now()->timestamp - (int) $date;
        abort_if($age > 300 || $age < -30, 401);

        return [$id, hex2bin($hash)];
    }
}
